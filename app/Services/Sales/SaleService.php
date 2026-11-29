<?php

namespace App\Services\Sales;

use App\Enums\CashMovementType;
use App\Enums\DiscountType;
use App\Enums\DocumentType;
use App\Enums\LedgerSource;
use App\Enums\PaymentStatus;
use App\Enums\PriceType;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Customer;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\PriceHistory;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Ledger\PartyLedgerService;
use App\Services\Payments\PaymentService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * إصدار فاتورة البيع: كل شيء في Transaction واحدة أو لا شيء.
 *
 * 1. التحقق والحساب (البنود، الخصومات، الدفعات، الدين) قبل أي كتابة.
 * 2. رأس الفاتورة برقم فريد.
 * 3. لكل بند: حركة مخزون (خروج بالمتوسط) + بند بلقطة السعر والتكلفة.
 * 4. قيد مدين على العميل بإجمالي الفاتورة (لغير العميل النقدي).
 * 5. الدفعات: سجل دفعة + توزيع على الفاتورة + حركة صندوق + قيد دائن.
 *
 * الفاتورة القادمة من جهاز كان دون إنترنت (createdOffline) تُقبل دائماً إن كانت سليمة،
 * والمخالفات (سعر قديم، تجاوز سقف دين، صلاحية) تُسجَّل للمراجعة بدل رفض بيع تم فعلاً.
 */
class SaleService
{
    private bool $approvalVerified = true;

    public function __construct(
        private readonly StockService $stock,
        private readonly PartyLedgerService $ledger,
        private readonly PaymentService $payments,
        private readonly DocumentNumberService $numbers,
    ) {}

    public function create(User $actor, Device $device, SaleInput $input): Sale
    {
        if ($input->uuid !== null && ($existing = Sale::query()->where('uuid', $input->uuid)->first()) !== null) {
            return $existing->load('items'); // وصلت مرتين (إعادة إرسال بعد انقطاع): نعيد نفس الفاتورة
        }

        if (! $actor->can('sales.create')) {
            throw new AuthorizationException('ليست لديك صلاحية البيع.');
        }

        if ($input->items === []) {
            throw new BusinessRuleException('الفاتورة لا تحتوي أي بند.');
        }

        $soldAt = $input->soldAt ?? now();
        $review = [];
        // الموافقة غير المتحقق منها مقبولة فقط لفاتورة صدرت دون إنترنت
        $this->approvalVerified = $input->approvalVerified;
        if (! $input->approvalVerified && ! $input->createdOffline) {
            throw new AuthorizationException('موافقة المدير تحتاج رمز PIN.');
        }
        $approver = $input->approvedBy !== null ? User::query()->find($input->approvedBy) : null;

        return DB::transaction(function () use ($actor, $device, $input, $soldAt, &$review, $approver): Sale {
            $customer = $this->resolveCustomer($actor, $input->customerId);

            // 1) البنود
            $lines = $this->buildLines($actor, $input, $soldAt, $approver, $review);
            $subtotal = BigDecimal::sum(BigDecimal::zero(), ...array_column($lines, 'line_total'));

            [$discountAmount, $discountValue] = $this->invoiceDiscount($actor, $input, $subtotal);
            $this->distributeDiscount($lines, $discountAmount);
            $total = $subtotal->minus($discountAmount);

            // 2) الدفعات والدين
            $methods = $this->resolvePayments($actor, $input);
            $paid = BigDecimal::sum(BigDecimal::zero(), ...array_column($methods, 'amount'));

            if ($paid->isGreaterThan($total)) {
                throw new BusinessRuleException('المبلغ المدفوع أكبر من إجمالي الفاتورة. الباقي للعميل لا يُسجَّل كدفعة.');
            }

            $due = $total->minus($paid);
            if ($due->isPositive()) {
                $this->checkCredit($actor, $approver, $customer, $due, $input->createdOffline, $review);
            }

            // 3) رأس الفاتورة
            $invoiceNo = $input->invoiceNo !== null
                ? $this->numbers->confirm($device, DocumentType::Sale, $input->invoiceNo)
                : $this->numbers->next($device, DocumentType::Sale, $soldAt);

            $sale = Sale::create([
                'uuid' => $input->uuid,
                'branch_id' => $actor->branch_id,
                'device_id' => $device->id,
                'invoice_no' => $invoiceNo,
                'customer_id' => $customer->id,
                'customer_name_snapshot' => $customer->is_walk_in ? null : $customer->name,
                'customer_phone_snapshot' => $customer->is_walk_in ? null : $customer->phone,
                'cashier_id' => $actor->id,
                'sold_at' => $soldAt,
                'status' => SaleStatus::Completed,
                'payment_status' => $total->isZero() ? PaymentStatus::Paid : PaymentStatus::Unpaid,
                'subtotal' => Money::str($subtotal),
                'discount_type' => $input->discountType,
                'discount_value' => Money::str($discountValue),
                'discount_amount' => Money::str($discountAmount),
                'total' => Money::str($total),
                'paid_amount' => '0.00',
                'returned_amount' => '0.00',
                'balance_due' => Money::str($total),
                'cost_total' => '0.00',
                'notes' => $input->notes,
                'created_offline' => $input->createdOffline,
                'synced_at' => $input->createdOffline ? now() : null,
            ]);

            // 4) المخزون والبنود
            $costTotal = BigDecimal::zero();
            foreach ($lines as $line) {
                /** @var ProductUnit $unit */
                $unit = $line['unit'];

                $movement = $this->stock->post(
                    $unit->product, StockMovementType::Sale, $line['base_quantity']->negated(), $actor, $device,
                    null, 'sale', $sale->id, $soldAt,
                );

                if ($input->createdOffline && Money::of($movement->qty_after)->isNegative()) {
                    $review[] = ['code' => 'negative_stock', 'product_id' => $unit->product_id, 'qty_after' => (string) $movement->qty_after];
                }

                $unitCost = Money::of($movement->unit_cost);
                $lineCost = Money::round2($line['base_quantity']->multipliedBy($unitCost));
                $costTotal = $costTotal->plus($lineCost);

                SaleItem::create([
                    'uuid' => $line['uuid'],
                    'sale_id' => $sale->id,
                    'product_id' => $unit->product_id,
                    'product_unit_id' => $unit->id,
                    'product_name_ar' => $unit->product->name_ar,
                    'product_name_en' => $unit->product->name_en,
                    'unit_code' => $unit->unit->code,
                    'conversion_factor' => (string) $unit->conversion_factor,
                    'list_price' => Money::str($line['list_price']),
                    'price_history_id' => $line['price_history_id'],
                    'quantity' => (string) $line['quantity'],
                    'base_quantity' => (string) $line['base_quantity'],
                    'unit_price' => Money::str($line['unit_price']),
                    'price_overridden' => $line['overridden'],
                    'override_reason' => $line['override_reason'],
                    'override_approved_by' => $line['overridden'] ? ($approver?->id ?? $actor->id) : null,
                    'discount_amount' => Money::str($line['discount']),
                    'invoice_discount_share' => Money::str($line['invoice_discount_share']),
                    'line_total' => Money::str($line['line_total']),
                    'unit_cost' => (string) $unitCost,
                    'line_cost' => Money::str($lineCost),
                ]);
            }

            $sale->cost_total = Money::str($costTotal);
            $sale->save();

            // 5) قيد الفاتورة على حساب العميل (العميل النقدي لا يملك حساباً)
            if (! $customer->is_walk_in) {
                $this->ledger->postCustomer(
                    $customer, LedgerSource::Sale, $sale->id, $total, '0',
                    "فاتورة {$invoiceNo}", $actor, $device, $soldAt,
                );
            }

            // 6) الدفعات
            foreach ($methods as ['method' => $method, 'amount' => $amount, 'uuid' => $paymentUuid]) {
                $this->payments->receiveFromCustomer(
                    $actor, $device, $customer, $amount, $method, [$sale->id => $amount],
                    $paymentUuid, $soldAt, null, null, CashMovementType::SalePayment,
                );
            }

            if ($review !== []) {
                $sale->forceFill(['review_required' => true, 'review_reasons' => $review])->save();
            }

            return $sale->fresh(['items', 'allocations']);
        });
    }

    private function resolveCustomer(User $actor, ?int $customerId): Customer
    {
        $query = Customer::query()->where('branch_id', $actor->branch_id);

        $customer = $customerId !== null
            ? $query->whereKey($customerId)->first()
            : $query->where('is_walk_in', true)->first();

        if ($customer === null) {
            throw (new ModelNotFoundException)->setModel(Customer::class, [$customerId]);
        }
        if (! $customer->is_active) {
            throw new BusinessRuleException("العميل {$customer->name} غير نشط.");
        }

        return $customer;
    }

    /**
     * @param  list<array<string, mixed>>  $review
     * @return list<array<string, mixed>>
     */
    private function buildLines(User $actor, SaleInput $input, $soldAt, ?User $approver, array &$review): array
    {
        $ids = array_map(fn (SaleItemInput $i) => $i->productUnitId, $input->items);
        $units = ProductUnit::query()->with(['product', 'unit'])->whereIn('id', $ids)->get()->keyBy('id');
        $lines = [];

        foreach ($input->items as $item) {
            $unit = $units->get($item->productUnitId);

            if ($unit === null || $unit->product->branch_id !== $actor->branch_id) {
                throw (new ModelNotFoundException)->setModel(ProductUnit::class, [$item->productUnitId]);
            }

            $name = $unit->product->name_ar;
            if (! $input->createdOffline && (! $unit->is_active || ! $unit->product->is_active)) {
                throw new BusinessRuleException("المنتج {$name} غير متاح للبيع.");
            }

            $quantity = Money::strict($item->quantity, 3, "كمية {$name}");
            if (! $quantity->isPositive()) {
                throw new BusinessRuleException("كمية {$name} يجب أن تكون أكبر من صفر.");
            }
            if (! $unit->unit->allows_fraction && ! $quantity->getFractionalPart()->isZero()) {
                throw new BusinessRuleException("الوحدة {$unit->unit->name_ar} لا تقبل كسوراً ({$name}).");
            }

            // السعر الرسمي الذي كان سارياً لحظة البيع
            $priceRow = PriceHistory::query()
                ->where('product_unit_id', $unit->id)
                ->effectiveAt(PriceType::Sale, $soldAt)
                ->first();

            if ($priceRow === null && $item->listPrice === null) {
                throw new BusinessRuleException("لا يوجد سعر بيع للمنتج {$name}.");
            }

            $serverList = $priceRow !== null ? Money::of($priceRow->new_price) : null;
            $listPrice = $serverList;

            if ($input->createdOffline && $item->listPrice !== null) {
                $listPrice = Money::strict($item->listPrice, 2, "سعر {$name}");
                if ($serverList === null || ! $listPrice->isEqualTo($serverList)) {
                    $review[] = [
                        'code' => 'stale_price', 'product_unit_id' => $unit->id,
                        'device_price' => (string) $listPrice, 'server_price' => $serverList !== null ? (string) $serverList : null,
                    ];
                }
            }

            $unitPrice = $item->unitPrice !== null ? Money::strict($item->unitPrice, 2, "سعر {$name}") : $listPrice;
            if ($unitPrice->isNegative()) {
                throw new BusinessRuleException("سعر {$name} لا يمكن أن يكون سالباً.");
            }

            $overridden = ! $unitPrice->isEqualTo($listPrice);
            if ($overridden) {
                if (blank($item->overrideReason)) {
                    throw new BusinessRuleException("يجب كتابة سبب السعر الخاص للمنتج {$name}.");
                }
                $this->requirePermission($actor, $approver, 'sales.price_override', 'unapproved_price_override', $input->createdOffline, $review, "السعر الخاص للمنتج {$name} يحتاج موافقة المدير.");
            }

            $gross = Money::round2($quantity->multipliedBy($unitPrice));
            $discount = Money::strict($item->discountAmount, 2, "خصم {$name}");
            if ($discount->isNegative() || $discount->isGreaterThan($gross)) {
                throw new BusinessRuleException("خصم {$name} غير صالح.");
            }
            if ($discount->isPositive()) {
                $this->requirePermission($actor, $approver, 'sales.discount', 'unapproved_discount', $input->createdOffline, $review, 'ليست لديك صلاحية الخصم.');
            }

            $lines[] = [
                'uuid' => $item->uuid,
                'unit' => $unit,
                'quantity' => $quantity,
                'base_quantity' => $quantity->multipliedBy(Money::of($unit->conversion_factor))->toScale(3, RoundingMode::HalfUp),
                'list_price' => $listPrice,
                'price_history_id' => $priceRow?->id,
                'unit_price' => $unitPrice,
                'overridden' => $overridden,
                'override_reason' => $overridden ? $item->overrideReason : null,
                'discount' => $discount,
                'line_total' => $gross->minus($discount),
                'invoice_discount_share' => BigDecimal::zero(),
            ];
        }

        return $lines;
    }

    /** @return array{0: BigDecimal, 1: BigDecimal} [قيمة الخصم، القيمة كما أُدخلت] */
    private function invoiceDiscount(User $actor, SaleInput $input, BigDecimal $subtotal): array
    {
        $value = Money::strict($input->discountValue, 2, 'خصم الفاتورة');

        if ($input->discountType === DiscountType::None || $value->isZero()) {
            return [BigDecimal::zero(), BigDecimal::zero()];
        }

        if ($value->isNegative()) {
            throw new BusinessRuleException('خصم الفاتورة لا يمكن أن يكون سالباً.');
        }

        $amount = match ($input->discountType) {
            DiscountType::Percent => $value->isGreaterThan(100)
                ? throw new BusinessRuleException('نسبة الخصم لا تتجاوز 100%.')
                : Money::round2($subtotal->multipliedBy($value)->dividedBy(100, 4, RoundingMode::HalfUp)),
            DiscountType::Amount => $value,
        };

        if ($amount->isGreaterThan($subtotal)) {
            throw new BusinessRuleException('خصم الفاتورة أكبر من مجموع البنود.');
        }

        if (! $actor->can('sales.discount') && ! $input->createdOffline) {
            throw new AuthorizationException('ليست لديك صلاحية الخصم.');
        }

        return [$amount, $value];
    }

    /**
     * توزيع خصم الفاتورة على البنود بنسبة كل بند، وفرق القروش للبند الأكبر،
     * حتى تُحسب ربحية كل صنف والمرتجعات بدقة.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function distributeDiscount(array &$lines, BigDecimal $discount): void
    {
        if ($discount->isZero()) {
            return;
        }

        $subtotal = BigDecimal::sum(BigDecimal::zero(), ...array_column($lines, 'line_total'));
        $assigned = BigDecimal::zero();
        $largest = 0;

        foreach ($lines as $i => $line) {
            $share = $line['line_total']->multipliedBy($discount)->dividedBy($subtotal, 2, RoundingMode::Down);
            $lines[$i]['invoice_discount_share'] = $share;
            $assigned = $assigned->plus($share);

            if ($line['line_total']->isGreaterThan($lines[$largest]['line_total'])) {
                $largest = $i;
            }
        }

        $lines[$largest]['invoice_discount_share'] = $lines[$largest]['invoice_discount_share']->plus($discount->minus($assigned));
    }

    /** @return list<array{method: PaymentMethod, amount: BigDecimal, uuid: ?string}> */
    private function resolvePayments(User $actor, SaleInput $input): array
    {
        $result = [];

        foreach ($input->payments as $payment) {
            $amount = Money::strict($payment->amount, 2, 'مبلغ الدفعة');
            if ($amount->isZero()) {
                continue;
            }
            if ($amount->isNegative()) {
                throw new BusinessRuleException('مبلغ الدفعة لا يمكن أن يكون سالباً.');
            }

            $method = PaymentMethod::query()
                ->where('branch_id', $actor->branch_id)
                ->where('is_active', true)
                ->find($payment->paymentMethodId);

            if ($method === null) {
                throw new BusinessRuleException('طريقة الدفع غير متاحة.');
            }

            $result[] = ['method' => $method, 'amount' => $amount, 'uuid' => $payment->uuid];
        }

        return $result;
    }

    /** @param  list<array<string, mixed>>  $review */
    private function checkCredit(User $actor, ?User $approver, Customer $customer, BigDecimal $due, bool $offline, array &$review): void
    {
        if ($customer->is_walk_in) {
            throw new BusinessRuleException('البيع بالدين يتطلب اختيار عميل مسجل.');
        }

        $this->requirePermission($actor, $approver, 'sales.on_credit', 'unapproved_credit', $offline, $review, 'ليست لديك صلاحية البيع بالدين.');

        if ($customer->credit_limit === null) {
            return;
        }

        $newBalance = Money::of($customer->balance)->plus($due);
        if ($newBalance->isGreaterThan(Money::of($customer->credit_limit))) {
            if ($offline) {
                $review[] = ['code' => 'credit_limit_exceeded', 'customer_id' => $customer->id, 'balance_after' => (string) $newBalance, 'limit' => (string) $customer->credit_limit];
            } elseif (! $approver?->can('customers.manage')) {
                throw new BusinessRuleException("تجاوز سقف الدين للعميل {$customer->name} (السقف {$customer->credit_limit}، الرصيد بعد الفاتورة {$newBalance}). يحتاج موافقة المدير.");
            }
        }
    }

    /**
     * صلاحية المستخدم نفسه، أو موافقة مستخدم آخر يملكها (PIN المدير على الجهاز).
     * دون إنترنت: لا نرفض بيعاً تم، بل نسجله للمراجعة.
     *
     * @param  list<array<string, mixed>>  $review
     */
    private function requirePermission(User $actor, ?User $approver, string $permission, string $reviewCode, bool $offline, array &$review, string $message): void
    {
        if ($actor->can($permission)) {
            return;
        }

        if ($approver !== null && $approver->is_active && $approver->can($permission)) {
            if (! $this->approvalVerified) {
                $review[] = ['code' => 'unverified_approval', 'permission' => $permission, 'approved_by' => $approver->id];
            }

            return;
        }

        if ($offline) {
            $review[] = ['code' => $reviewCode, 'permission' => $permission];

            return;
        }

        throw new AuthorizationException($message);
    }
}
