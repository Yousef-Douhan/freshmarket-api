<?php

namespace App\Services\Sales;

use App\Enums\DocumentType;
use App\Enums\LedgerSource;
use App\Enums\StockMovementType;
use App\Enums\WastageReason;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Services\Inventory\StockService;
use App\Services\Inventory\WastageService;
use App\Services\Ledger\PartyLedgerService;
use App\Services\Payments\PaymentService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * مرتجع مبيعات جزئي أو كامل.
 *
 * القيمة = الكمية × السعر الصافي للبند بعد حصته من خصم الفاتورة.
 * تُخصم أولاً من المتبقي على الفاتورة، وما يزيد:
 *   cash    = يُرد نقداً من حساب طريقة الدفع المختارة (الافتراضي: الصندوق النقدي).
 *   account = يبقى رصيداً دائناً للعميل.
 * البضاعة الصالحة تعود للمخزون؛ التالفة تعود ثم تخرج كهدر بنفس التكلفة.
 */
class SaleReturnService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly PartyLedgerService $ledger,
        private readonly PaymentService $payments,
        private readonly DocumentNumberService $numbers,
        private readonly WastageService $wastage,
    ) {}

    /**
     * @param  list<array{sale_item_id: int, quantity: string, condition: string}>  $lines
     */
    public function create(
        User $actor,
        Device $device,
        Sale $sale,
        array $lines,
        string $reason,
        string $refundMethod = SaleVoidService::REFUND_CASH,
        ?int $paymentMethodId = null,
        ?string $uuid = null,
    ): SaleReturn {
        if ($uuid !== null && ($existing = SaleReturn::query()->where('uuid', $uuid)->first()) !== null) {
            return $existing->load('items');
        }

        if (! $actor->can('sales.return')) {
            throw new AuthorizationException('ليست لديك صلاحية المرتجعات.');
        }
        if (blank($reason)) {
            throw new BusinessRuleException('سبب المرتجع مطلوب.');
        }
        if ($lines === []) {
            throw new BusinessRuleException('المرتجع لا يحتوي أي بند.');
        }
        if (! in_array($refundMethod, [SaleVoidService::REFUND_CASH, SaleVoidService::REFUND_ACCOUNT], true)) {
            throw new BusinessRuleException('طريقة الرد غير صالحة.');
        }

        return DB::transaction(function () use ($actor, $device, $sale, $lines, $reason, $refundMethod, $paymentMethodId, $uuid): SaleReturn {
            /** @var Sale $sale */
            $sale = Sale::query()->with(['customer'])->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->isVoided()) {
                throw new BusinessRuleException("الفاتورة {$sale->invoice_no} ملغاة.");
            }

            $customer = $sale->customer;
            if ($customer->is_walk_in && $refundMethod === SaleVoidService::REFUND_ACCOUNT) {
                throw new BusinessRuleException('العميل النقدي لا يملك رصيداً: المرتجع يُرد نقداً.');
            }

            $items = SaleItem::query()
                ->with(['product', 'productUnit.unit'])
                ->where('sale_id', $sale->id)
                ->whereIn('id', array_column($lines, 'sale_item_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $now = now();
            $prepared = [];
            $total = BigDecimal::zero();
            $costTotal = BigDecimal::zero();
            $seen = [];

            foreach ($lines as $line) {
                $itemId = (int) $line['sale_item_id'];
                $item = $items->get($itemId);

                if ($item === null) {
                    throw new BusinessRuleException("البند {$itemId} ليس من هذه الفاتورة.");
                }
                if (isset($seen[$itemId])) {
                    throw new BusinessRuleException("البند {$item->product_name_ar} مكرر في المرتجع.");
                }
                $seen[$itemId] = true;

                if (! in_array($line['condition'], ['resellable', 'damaged'], true)) {
                    throw new BusinessRuleException('حالة البضاعة المرتجعة غير صالحة.');
                }

                $qty = Money::strict($line['quantity'], 3, "كمية {$item->product_name_ar}");
                $available = Money::of($item->quantity)->minus(Money::of($item->returned_quantity));

                if (! $qty->isPositive() || $qty->isGreaterThan($available)) {
                    throw new BusinessRuleException("كمية مرتجع {$item->product_name_ar} أكبر من المتبقي ({$available}).");
                }
                if (! $item->productUnit->unit->allows_fraction && ! $qty->getFractionalPart()->isZero()) {
                    throw new BusinessRuleException("الوحدة {$item->unit_code} لا تقبل كسوراً.");
                }

                // السعر الصافي للوحدة بعد خصم البند وحصته من خصم الفاتورة
                $net = Money::of($item->line_total)->minus(Money::of($item->invoice_discount_share));
                $unitNet = $net->dividedBy(Money::of($item->quantity), 4, RoundingMode::HalfUp);
                $isFullRemainder = $qty->isEqualTo($available);

                // آخر جزء من البند يأخذ الباقي بالضبط، حتى لا تبقى قروش من التقريب
                $lineTotal = $isFullRemainder
                    ? $net->minus($this->alreadyReturnedValue($item))
                    : Money::round2($qty->multipliedBy($unitNet));

                $baseQty = $qty->multipliedBy(Money::of($item->conversion_factor))->toScale(3, RoundingMode::HalfUp);
                $unitCost = Money::of($item->unit_cost);
                $lineCost = Money::round2($baseQty->multipliedBy($unitCost));

                $prepared[] = compact('item', 'qty', 'baseQty', 'unitNet', 'lineTotal', 'unitCost', 'lineCost') + ['condition' => $line['condition']];
                $total = $total->plus($lineTotal);
                $costTotal = $costTotal->plus($lineCost);
            }

            if (! $total->isPositive()) {
                throw new BusinessRuleException('قيمة المرتجع صفر.');
            }

            // التوزيع: على المتبقي أولاً، ثم الزائد
            $due = Money::of($sale->balance_due);
            $applied = Money::min($total, $due);
            $excess = $total->minus($applied);

            $cashAccountId = null;
            if ($excess->isPositive() && $refundMethod === SaleVoidService::REFUND_CASH) {
                $method = $paymentMethodId !== null
                    ? PaymentMethod::query()->where('branch_id', $sale->branch_id)->where('is_active', true)->findOrFail($paymentMethodId)
                    : PaymentMethod::query()->where('branch_id', $sale->branch_id)->where('code', PaymentMethod::CASH)->firstOrFail();
                $cashAccountId = $method->cash_account_id;
            }

            $return = SaleReturn::create([
                'uuid' => $uuid,
                'branch_id' => $sale->branch_id,
                'device_id' => $device->id,
                'return_no' => $this->numbers->next($device, DocumentType::SaleReturn, $now),
                'sale_id' => $sale->id,
                'customer_id' => $customer->id,
                'returned_at' => $now,
                'refund_method' => $refundMethod,
                'cash_account_id' => $cashAccountId,
                'total' => Money::str($total),
                'applied_to_due' => Money::str($applied),
                'refunded_amount' => Money::str($excess),
                'cost_total' => Money::str($costTotal),
                'reason' => $reason,
                'created_by' => $actor->id,
            ]);

            foreach ($prepared as $p) {
                /** @var SaleItem $item */
                $item = $p['item'];

                SaleReturnItem::create([
                    'sale_return_id' => $return->id,
                    'sale_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'quantity' => (string) $p['qty'],
                    'base_quantity' => (string) $p['baseQty'],
                    'unit_price' => (string) $p['unitNet'],
                    'line_total' => Money::str($p['lineTotal']),
                    'unit_cost' => (string) $p['unitCost'],
                    'line_cost' => Money::str($p['lineCost']),
                    'condition' => $p['condition'],
                ]);

                $item->returned_quantity = (string) Money::of($item->returned_quantity)->plus($p['qty']);
                $item->save();

                $this->stock->post(
                    $item->product, StockMovementType::SaleReturn, $p['baseQty'], $actor, $device,
                    $p['unitCost'], 'sale_return', $return->id, $now, $reason,
                );

                if ($p['condition'] === 'damaged') {
                    // يُسجَّل في سجل التالف حتى يظهر في تقرير الهدر؛ صلاحية المرتجع تكفي هنا
                    $this->wastage->record(
                        $actor, $device, $item->product, $p['baseQty'], WastageReason::ReturnedDamaged,
                        "من المرتجع {$return->return_no}", null, $p['unitCost'], $return->id, $now, authorize: false,
                    );
                }
            }

            // الفاتورة: كل قيمة المرتجع في returned_amount، والزائد يُطرح من المدفوع الصافي
            $sale->returned_amount = Money::str(Money::of($sale->returned_amount)->plus($total));
            if ($excess->isPositive()) {
                $sale->paid_amount = Money::str(Money::of($sale->paid_amount)->minus($excess));
            }
            $sale->refreshPaymentState();
            $sale->save();

            $label = "مرتجع {$return->return_no} للفاتورة {$sale->invoice_no}";

            if (! $customer->is_walk_in) {
                $this->ledger->postCustomer($customer, LedgerSource::SaleReturn, $return->id, '0', $total, $label, $actor, $device, $now);
            }

            if ($cashAccountId !== null) {
                $this->payments->refundToCustomer(
                    $actor, $device, $customer, $excess, $cashAccountId, 'sale_return', $return->id, "رد نقدي - {$label}", $now,
                );
            }

            return $return->load('items');
        });
    }

    /** قيمة ما أُرجع سابقاً من نفس البند (لتقريب آخر جزء بدقة). */
    private function alreadyReturnedValue(SaleItem $item): BigDecimal
    {
        $sum = SaleReturnItem::query()->where('sale_item_id', $item->id)->sum('line_total');

        return Money::of((string) $sum);
    }
}
