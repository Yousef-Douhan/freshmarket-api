<?php

namespace App\Services\Payments;

use App\Enums\CashMovementType;
use App\Enums\DocumentType;
use App\Enums\LedgerSource;
use App\Enums\PaymentDirection;
use App\Enums\SaleStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Services\Ledger\CashLedgerService;
use App\Services\Ledger\PartyLedgerService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * استلام دفعات العملاء (القسم 8.1 في وثيقة التحليل).
 * كل دفعة سجل مستقل لا يُعدَّل، تُوزَّع على فاتورة محددة أو على الأقدم أولاً (FIFO)،
 * والباقي غير الموزَّع يبقى دفعة مقدمة في رصيد العميل.
 */
class PaymentService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly PartyLedgerService $ledger,
        private readonly CashLedgerService $cash,
    ) {}

    /**
     * @param  array<int, BigDecimal|string>|null  $allocations  [sale_id => amount]، أو null للتوزيع التلقائي FIFO
     */
    public function receiveFromCustomer(
        User $actor,
        Device $device,
        Customer $customer,
        BigDecimal|string $amount,
        PaymentMethod $method,
        ?array $allocations = null,
        ?string $uuid = null,
        ?CarbonInterface $paidAt = null,
        ?string $notes = null,
        ?string $reference = null,
        CashMovementType $cashType = CashMovementType::CustomerPayment,
    ): Payment {
        if ($uuid !== null && ($existing = Payment::query()->where('uuid', $uuid)->first()) !== null) {
            return $existing->load('allocations'); // نفس الدفعة وصلت مرتين: لا تُسجَّل ثانية
        }

        if (! $actor->can('payments.receive')) {
            throw new AuthorizationException('ليست لديك صلاحية استلام الدفعات.');
        }

        $amount = Money::strict($amount, 2, 'مبلغ الدفعة');
        if (! $amount->isPositive()) {
            throw new BusinessRuleException('مبلغ الدفعة يجب أن يكون أكبر من صفر.');
        }

        if ($customer->is_walk_in && $allocations === null) {
            throw new BusinessRuleException('العميل النقدي لا يملك رصيداً: يجب ربط الدفعة بفاتورة.');
        }

        if (! $method->is_active || $method->branch_id !== $customer->branch_id) {
            throw new BusinessRuleException('طريقة الدفع غير متاحة.');
        }

        $paidAt ??= now();

        return DB::transaction(function () use ($actor, $device, $customer, $amount, $method, $allocations, $uuid, $paidAt, $notes, $reference, $cashType): Payment {
            $plan = $allocations === null
                ? $this->planFifo($customer, $amount)
                : $this->planExplicit($customer, $amount, $allocations);

            $allocated = BigDecimal::sum(BigDecimal::zero(), ...array_column($plan, 'amount'));

            $payment = Payment::create([
                'uuid' => $uuid,
                'branch_id' => $customer->branch_id,
                'device_id' => $device->id,
                'receipt_no' => $this->numbers->next($device, DocumentType::Payment, $paidAt),
                'direction' => PaymentDirection::In,
                'customer_id' => $customer->id,
                'payment_method_id' => $method->id,
                'cash_account_id' => $method->cash_account_id,
                'cash_shift_id' => $this->cash->openShiftId($device, $method->cash_account_id),
                'amount' => (string) $amount,
                'allocated_amount' => Money::str($allocated),
                'paid_at' => $paidAt,
                'reference' => $reference,
                'status' => 'posted',
                'received_by' => $actor->id,
                'notes' => $notes,
            ]);

            foreach ($plan as ['sale' => $sale, 'amount' => $part]) {
                PaymentAllocation::create([
                    'payment_id' => $payment->id,
                    'sale_id' => $sale->id,
                    'amount' => (string) $part,
                ]);

                $sale->paid_amount = Money::str(Money::of($sale->paid_amount)->plus($part));
                $sale->refreshPaymentState();
                $sale->save();
            }

            $this->cash->post(
                $method->cash_account_id, PaymentDirection::In, $amount, $cashType, $actor, $device,
                'payment', $payment->id, $paidAt, $payment->receipt_no,
            );

            if (! $customer->is_walk_in) {
                $this->ledger->postCustomer(
                    $customer, LedgerSource::Payment, $payment->id, '0', $amount,
                    "دفعة {$payment->receipt_no}", $actor, $device, $paidAt,
                );
            }

            return $payment->load('allocations');
        });
    }

    /**
     * التوزيع على الفواتير غير المسددة من الأقدم للأحدث.
     *
     * @return list<array{sale: Sale, amount: BigDecimal}>
     */
    private function planFifo(Customer $customer, BigDecimal $amount): array
    {
        $remaining = $amount;
        $plan = [];

        $sales = Sale::query()
            ->where('customer_id', $customer->id)
            ->where('status', SaleStatus::Completed->value)
            ->where('balance_due', '>', 0)
            ->orderBy('sold_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($sales as $sale) {
            if (! $remaining->isPositive()) {
                break;
            }

            $part = Money::min($remaining, Money::of($sale->balance_due));
            $plan[] = ['sale' => $sale, 'amount' => $part];
            $remaining = $remaining->minus($part);
        }

        return $plan;
    }

    /**
     * @param  array<int, BigDecimal|string>  $allocations
     * @return list<array{sale: Sale, amount: BigDecimal}>
     */
    private function planExplicit(Customer $customer, BigDecimal $amount, array $allocations): array
    {
        $plan = [];
        $total = BigDecimal::zero();

        $sales = Sale::query()->whereIn('id', array_keys($allocations))->lockForUpdate()->get()->keyBy('id');

        foreach ($allocations as $saleId => $part) {
            $sale = $sales->get($saleId);
            $part = Money::strict($part, 2, 'مبلغ التوزيع');

            if ($sale === null || $sale->customer_id !== $customer->id) {
                throw new BusinessRuleException("الفاتورة {$saleId} لا تخص هذا العميل.");
            }
            if ($sale->isVoided()) {
                throw new BusinessRuleException("الفاتورة {$sale->invoice_no} ملغاة.");
            }
            if (! $part->isPositive() || $part->isGreaterThan(Money::of($sale->balance_due))) {
                throw new BusinessRuleException("المبلغ الموزع على الفاتورة {$sale->invoice_no} أكبر من المتبقي عليها.");
            }

            $plan[] = ['sale' => $sale, 'amount' => $part];
            $total = $total->plus($part);
        }

        if ($total->isGreaterThan($amount)) {
            throw new BusinessRuleException('مجموع التوزيع أكبر من مبلغ الدفعة.');
        }

        return $plan;
    }

    /**
     * رد مبلغ للعميل من حساب نقد (إلغاء فاتورة أو مرتجع): حركة صندوق خارجة،
     * وقيد مدين على حسابه يعادل الرصيد الدائن الذي نشأ من الإلغاء أو المرتجع.
     */
    public function refundToCustomer(
        User $actor,
        ?Device $device,
        Customer $customer,
        BigDecimal|string $amount,
        int $cashAccountId,
        string $sourceType,
        int $sourceId,
        string $description,
        ?CarbonInterface $at = null,
    ): void {
        $amount = Money::round2($amount);
        if (! $amount->isPositive()) {
            return;
        }

        $this->cash->post(
            $cashAccountId, PaymentDirection::Out, $amount, CashMovementType::Refund, $actor, $device,
            $sourceType, $sourceId, $at, $description,
        );

        if (! $customer->is_walk_in) {
            $this->ledger->postCustomer(
                $customer, LedgerSource::PaymentReversal, $sourceId, $amount, '0',
                $description, $actor, $device, $at,
            );
        }
    }
}
