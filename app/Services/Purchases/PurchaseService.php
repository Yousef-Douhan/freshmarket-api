<?php

namespace App\Services\Purchases;

use App\Enums\DocumentType;
use App\Enums\LedgerSource;
use App\Enums\PaymentStatus;
use App\Enums\PriceChangeMethod;
use App\Enums\PriceType;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NoPriceChangesException;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Ledger\PartyLedgerService;
use App\Services\Payments\SupplierPaymentService;
use App\Services\Pricing\PriceChangeItem;
use App\Services\Pricing\PriceService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * تسجيل فاتورة شراء (سيناريو UC-01):
 *
 * 1. حساب البنود والإجمالي = Σبنود − خصم الفاتورة + مصاريف إضافية.
 * 2. توزيع خصم الفاتورة والمصاريف على البنود بنسبة قيمتها، وحساب
 *    التكلفة الفعلية لكل وحدة أساسية (landed cost).
 * 3. حركة مخزون داخلة بهذه التكلفة (تحدّث المتوسط المرجّح)، ودفعة بتاريخ انتهاء إن كان المنتج يتتبعها.
 * 4. قيد دائن للمورد بالإجمالي، ودفعات الاستلام إن وُجدت.
 * 5. اختيارياً: تحديث سعر الشراء الحالي عبر PriceService (يدخل السجل التاريخي).
 */
class PurchaseService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly PartyLedgerService $ledger,
        private readonly SupplierPaymentService $payments,
        private readonly DocumentNumberService $numbers,
        private readonly PriceService $prices,
    ) {}

    public function create(User $actor, Device $device, PurchaseInput $input): Purchase
    {
        if ($input->uuid !== null && ($existing = Purchase::query()->where('uuid', $input->uuid)->first()) !== null) {
            return $existing->load('items');
        }

        if (! $actor->can('purchases.manage')) {
            throw new AuthorizationException('ليست لديك صلاحية تسجيل المشتريات.');
        }
        if ($input->updatePurchasePrices && ! $actor->can('prices.update')) {
            throw new AuthorizationException('تحديث أسعار الشراء يحتاج صلاحية تغيير الأسعار.');
        }
        if ($input->items === []) {
            throw new BusinessRuleException('فاتورة الشراء لا تحتوي أي بند.');
        }

        $purchasedAt = $input->purchasedAt ?? now();

        return DB::transaction(function () use ($actor, $device, $input, $purchasedAt): Purchase {
            $supplier = Supplier::query()
                ->where('branch_id', $actor->branch_id)
                ->where('is_active', true)
                ->find($input->supplierId)
                ?? throw (new ModelNotFoundException)->setModel(Supplier::class, [$input->supplierId]);

            $lines = $this->buildLines($actor, $input);
            $subtotal = BigDecimal::sum(BigDecimal::zero(), ...array_column($lines, 'line_total'));

            $discount = Money::strict($input->discountAmount, 2, 'خصم الفاتورة');
            $extra = Money::strict($input->extraCosts, 2, 'المصاريف الإضافية');
            if ($discount->isNegative() || $discount->isGreaterThan($subtotal)) {
                throw new BusinessRuleException('خصم فاتورة الشراء غير صالح.');
            }
            if ($extra->isNegative()) {
                throw new BusinessRuleException('المصاريف الإضافية لا يمكن أن تكون سالبة.');
            }

            $this->spread($lines, $discount, 'discount_share');
            $this->spread($lines, $extra, 'extra_cost_share');
            $total = $subtotal->minus($discount)->plus($extra);

            $paymentLines = $this->resolvePayments($actor, $input);
            $paid = BigDecimal::sum(BigDecimal::zero(), ...array_column($paymentLines, 'amount'));
            if ($paid->isGreaterThan($total)) {
                throw new BusinessRuleException('المدفوع للمورد أكبر من إجمالي الفاتورة.');
            }

            $purchase = Purchase::create([
                'uuid' => $input->uuid,
                'branch_id' => $actor->branch_id,
                'device_id' => $device->id,
                'purchase_no' => $this->numbers->next($device, DocumentType::Purchase, $purchasedAt),
                'supplier_invoice_no' => $input->supplierInvoiceNo,
                'supplier_id' => $supplier->id,
                'purchased_at' => $purchasedAt,
                'status' => 'received',
                'payment_status' => $total->isZero() ? PaymentStatus::Paid : PaymentStatus::Unpaid,
                'subtotal' => Money::str($subtotal),
                'discount_amount' => Money::str($discount),
                'extra_costs' => Money::str($extra),
                'total' => Money::str($total),
                'paid_amount' => '0.00',
                'returned_amount' => '0.00',
                'balance_due' => Money::str($total),
                'notes' => $input->notes,
                'created_by' => $actor->id,
            ]);

            $priceItems = [];

            foreach ($lines as $line) {
                /** @var ProductUnit $unit */
                $unit = $line['unit'];
                $landedLine = $line['line_total']->minus($line['discount_share'])->plus($line['extra_cost_share']);
                $landedUnitCost = $landedLine->dividedBy($line['base_quantity'], 4, RoundingMode::HalfUp);

                $item = PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $unit->product_id,
                    'product_unit_id' => $unit->id,
                    'unit_code' => $unit->unit->code,
                    'quantity' => (string) $line['quantity'],
                    'conversion_factor' => (string) $unit->conversion_factor,
                    'base_quantity' => (string) $line['base_quantity'],
                    'unit_cost' => Money::str($line['unit_cost']),
                    'discount_amount' => Money::str($line['discount']),
                    'line_total' => Money::str($line['line_total']),
                    'discount_share' => Money::str($line['discount_share']),
                    'extra_cost_share' => Money::str($line['extra_cost_share']),
                    'landed_unit_cost' => (string) $landedUnitCost,
                    'expiry_date' => $line['expiry_date'],
                ]);

                $batchId = null;
                if ($unit->product->track_batches) {
                    $batchId = StockBatch::create([
                        'branch_id' => $purchase->branch_id,
                        'product_id' => $unit->product_id,
                        'purchase_item_id' => $item->id,
                        'received_at' => $purchasedAt,
                        'expiry_date' => $line['expiry_date']
                            ?? ($unit->product->shelf_life_days ? CarbonImmutable::parse($purchasedAt)->addDays($unit->product->shelf_life_days)->toDateString() : null),
                        'initial_qty' => (string) $line['base_quantity'],
                        'remaining_qty' => (string) $line['base_quantity'],
                        'unit_cost' => (string) $landedUnitCost,
                        'status' => 'active',
                    ])->id;
                }

                $this->stock->post(
                    $unit->product, StockMovementType::Purchase, $line['base_quantity'], $actor, $device,
                    $landedUnitCost, 'purchase', $purchase->id, $purchasedAt, null, $batchId,
                );

                if ($input->updatePurchasePrices) {
                    $priceItems[$unit->id] = new PriceChangeItem($unit->id, PriceType::Purchase, Money::str($line['unit_cost']));
                }
            }

            $this->ledger->postSupplier(
                $supplier, LedgerSource::Purchase, $purchase->id, '0', $total,
                "فاتورة شراء {$purchase->purchase_no}".($input->supplierInvoiceNo ? " (مورد: {$input->supplierInvoiceNo})" : ''),
                $actor, $device, $purchasedAt,
            );

            foreach ($paymentLines as ['method' => $method, 'amount' => $amount, 'uuid' => $paymentUuid]) {
                $this->payments->pay($actor, $device, $supplier, $amount, $method, [$purchase->id => $amount], $paymentUuid, $purchasedAt);
            }

            if ($priceItems !== []) {
                try {
                    $this->prices->apply($actor, array_values($priceItems), PriceChangeMethod::FromPurchase, "من فاتورة الشراء {$purchase->purchase_no}", $device);
                } catch (NoPriceChangesException) {
                    // الأسعار لم تتغير: لا شيء يُسجَّل
                }
            }

            return $purchase->fresh(['items', 'supplier']);
        });
    }

    /** @return list<array<string, mixed>> */
    private function buildLines(User $actor, PurchaseInput $input): array
    {
        $ids = array_map(fn (PurchaseItemInput $i) => $i->productUnitId, $input->items);
        $units = ProductUnit::query()->with(['product', 'unit'])->whereIn('id', $ids)->get()->keyBy('id');
        $lines = [];

        foreach ($input->items as $item) {
            $unit = $units->get($item->productUnitId);
            if ($unit === null || $unit->product->branch_id !== $actor->branch_id) {
                throw (new ModelNotFoundException)->setModel(ProductUnit::class, [$item->productUnitId]);
            }

            $name = $unit->product->name_ar;
            $quantity = Money::strict($item->quantity, 3, "كمية {$name}");
            if (! $quantity->isPositive()) {
                throw new BusinessRuleException("كمية {$name} يجب أن تكون أكبر من صفر.");
            }
            if (! $unit->unit->allows_fraction && ! $quantity->getFractionalPart()->isZero()) {
                throw new BusinessRuleException("الوحدة {$unit->unit->name_ar} لا تقبل كسوراً ({$name}).");
            }

            $unitCost = Money::strict($item->unitCost, 2, "سعر شراء {$name}");
            if ($unitCost->isNegative()) {
                throw new BusinessRuleException("سعر شراء {$name} لا يمكن أن يكون سالباً.");
            }

            $gross = Money::round2($quantity->multipliedBy($unitCost));
            $discount = Money::strict($item->discountAmount, 2, "خصم {$name}");
            if ($discount->isNegative() || $discount->isGreaterThan($gross)) {
                throw new BusinessRuleException("خصم {$name} غير صالح.");
            }

            $lines[] = [
                'unit' => $unit,
                'quantity' => $quantity,
                'base_quantity' => $quantity->multipliedBy(Money::of($unit->conversion_factor))->toScale(3, RoundingMode::HalfUp),
                'unit_cost' => $unitCost,
                'discount' => $discount,
                'line_total' => $gross->minus($discount),
                'discount_share' => BigDecimal::zero(),
                'extra_cost_share' => BigDecimal::zero(),
                'expiry_date' => $item->expiryDate,
            ];
        }

        return $lines;
    }

    /**
     * توزيع مبلغ على البنود بنسبة قيمة كل بند، وفرق القروش على البند الأكبر.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function spread(array &$lines, BigDecimal $amount, string $key): void
    {
        if ($amount->isZero()) {
            return;
        }

        $base = BigDecimal::sum(BigDecimal::zero(), ...array_column($lines, 'line_total'));
        $assigned = BigDecimal::zero();
        $largest = 0;

        foreach ($lines as $i => $line) {
            $share = $base->isZero()
                ? BigDecimal::zero()
                : $line['line_total']->multipliedBy($amount)->dividedBy($base, 2, RoundingMode::Down);
            $lines[$i][$key] = $share;
            $assigned = $assigned->plus($share);

            if ($line['line_total']->isGreaterThan($lines[$largest]['line_total'])) {
                $largest = $i;
            }
        }

        $lines[$largest][$key] = $lines[$largest][$key]->plus($amount->minus($assigned));
    }

    /** @return list<array{method: PaymentMethod, amount: BigDecimal, uuid: ?string}> */
    private function resolvePayments(User $actor, PurchaseInput $input): array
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
                ->find($payment->paymentMethodId)
                ?? throw new BusinessRuleException('طريقة الدفع غير متاحة.');

            $result[] = ['method' => $method, 'amount' => $amount, 'uuid' => $payment->uuid];
        }

        return $result;
    }
}
