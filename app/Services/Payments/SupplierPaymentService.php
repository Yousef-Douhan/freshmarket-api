<?php

namespace App\Services\Payments;

use App\Enums\CashMovementType;
use App\Enums\DocumentType;
use App\Enums\LedgerSource;
use App\Enums\PaymentDirection;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Services\Ledger\CashLedgerService;
use App\Services\Ledger\PartyLedgerService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * الدفع للموردين: نفس منطق دفعات العملاء بالاتجاه المعاكس.
 * سجل دفعة (out) + توزيع على فواتير الشراء + حركة صندوق خارجة + قيد مدين على المورد.
 *
 * الصلاحية يفحصها المستدعي: suppliers.pay للدفعة المستقلة،
 * و purchases.manage للدفعة المسجلة مع فاتورة الشراء عند الاستلام.
 */
class SupplierPaymentService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly PartyLedgerService $ledger,
        private readonly CashLedgerService $cash,
    ) {}

    /**
     * @param  array<int, BigDecimal|string>|null  $allocations  [purchase_id => amount] أو null للأقدم أولاً
     */
    public function pay(
        User $actor,
        Device $device,
        Supplier $supplier,
        BigDecimal|string $amount,
        PaymentMethod $method,
        ?array $allocations = null,
        ?string $uuid = null,
        ?CarbonInterface $paidAt = null,
        ?string $notes = null,
        ?string $reference = null,
    ): Payment {
        if ($uuid !== null && ($existing = Payment::query()->where('uuid', $uuid)->first()) !== null) {
            return $existing->load('allocations');
        }

        $amount = Money::strict($amount, 2, 'مبلغ الدفعة');
        if (! $amount->isPositive()) {
            throw new BusinessRuleException('مبلغ الدفعة يجب أن يكون أكبر من صفر.');
        }
        if (! $method->is_active || $method->branch_id !== $supplier->branch_id) {
            throw new BusinessRuleException('طريقة الدفع غير متاحة.');
        }

        $paidAt ??= now();

        return DB::transaction(function () use ($actor, $device, $supplier, $amount, $method, $allocations, $uuid, $paidAt, $notes, $reference): Payment {
            $plan = $allocations === null
                ? $this->planFifo($supplier, $amount)
                : $this->planExplicit($supplier, $amount, $allocations);

            $allocated = BigDecimal::sum(BigDecimal::zero(), ...array_column($plan, 'amount'));

            $payment = Payment::create([
                'uuid' => $uuid,
                'branch_id' => $supplier->branch_id,
                'device_id' => $device->id,
                'receipt_no' => $this->numbers->next($device, DocumentType::Payment, $paidAt),
                'direction' => PaymentDirection::Out,
                'supplier_id' => $supplier->id,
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

            foreach ($plan as ['purchase' => $purchase, 'amount' => $part]) {
                PaymentAllocation::create(['payment_id' => $payment->id, 'purchase_id' => $purchase->id, 'amount' => (string) $part]);

                $purchase->paid_amount = Money::str(Money::of($purchase->paid_amount)->plus($part));
                $purchase->refreshPaymentState();
                $purchase->save();
            }

            $this->cash->post(
                $method->cash_account_id, PaymentDirection::Out, $amount, CashMovementType::SupplierPayment,
                $actor, $device, 'payment', $payment->id, $paidAt, $payment->receipt_no,
            );

            $this->ledger->postSupplier(
                $supplier, LedgerSource::Payment, $payment->id, $amount, '0',
                "دفعة للمورد {$payment->receipt_no}", $actor, $device, $paidAt,
            );

            return $payment->load('allocations');
        });
    }

    /**
     * استرداد مبلغ من المورد (إلغاء فاتورة شراء مدفوعة): حركة صندوق داخلة + قيد دائن على المورد.
     */
    public function refundFromSupplier(
        User $actor,
        ?Device $device,
        Supplier $supplier,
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

        $this->cash->post($cashAccountId, PaymentDirection::In, $amount, CashMovementType::Refund, $actor, $device, $sourceType, $sourceId, $at, $description);
        $this->ledger->postSupplier($supplier, LedgerSource::PaymentReversal, $sourceId, '0', $amount, $description, $actor, $device, $at);
    }

    /** @return list<array{purchase: Purchase, amount: BigDecimal}> */
    private function planFifo(Supplier $supplier, BigDecimal $amount): array
    {
        $remaining = $amount;
        $plan = [];

        $purchases = Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', 'received')
            ->where('balance_due', '>', 0)
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($purchases as $purchase) {
            if (! $remaining->isPositive()) {
                break;
            }
            $part = Money::min($remaining, Money::of($purchase->balance_due));
            $plan[] = ['purchase' => $purchase, 'amount' => $part];
            $remaining = $remaining->minus($part);
        }

        return $plan;
    }

    /**
     * @param  array<int, BigDecimal|string>  $allocations
     * @return list<array{purchase: Purchase, amount: BigDecimal}>
     */
    private function planExplicit(Supplier $supplier, BigDecimal $amount, array $allocations): array
    {
        $plan = [];
        $total = BigDecimal::zero();
        $purchases = Purchase::query()->whereIn('id', array_keys($allocations))->lockForUpdate()->get()->keyBy('id');

        foreach ($allocations as $purchaseId => $part) {
            $purchase = $purchases->get($purchaseId);
            $part = Money::strict($part, 2, 'مبلغ التوزيع');

            if ($purchase === null || $purchase->supplier_id !== $supplier->id) {
                throw new BusinessRuleException("فاتورة الشراء {$purchaseId} لا تخص هذا المورد.");
            }
            if ($purchase->isVoided()) {
                throw new BusinessRuleException("فاتورة الشراء {$purchase->purchase_no} ملغاة.");
            }
            if (! $part->isPositive() || $part->isGreaterThan(Money::of($purchase->balance_due))) {
                throw new BusinessRuleException("المبلغ الموزع على {$purchase->purchase_no} أكبر من المتبقي عليها.");
            }

            $plan[] = ['purchase' => $purchase, 'amount' => $part];
            $total = $total->plus($part);
        }

        if ($total->isGreaterThan($amount)) {
            throw new BusinessRuleException('مجموع التوزيع أكبر من مبلغ الدفعة.');
        }

        return $plan;
    }
}
