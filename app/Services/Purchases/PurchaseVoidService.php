<?php

namespace App\Services\Purchases;

use App\Enums\LedgerSource;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Purchase;
use App\Models\StockBatch;
use App\Models\User;
use App\Services\Inventory\StockService;
use App\Services\Ledger\PartyLedgerService;
use App\Services\Payments\SupplierPaymentService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * إلغاء فاتورة شراء بقيود عكسية: خروج الكميات بتكلفتها الفعلية، قيد مدين على المورد،
 * والمدفوع إما يُسترد نقداً (cash) أو يبقى رصيداً لنا عند المورد (account).
 * إن كانت البضاعة قد بيعت، قد يصبح المخزون سالباً؛ هذا مقصود ويظهر في تقرير المخزون.
 */
class PurchaseVoidService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly PartyLedgerService $ledger,
        private readonly SupplierPaymentService $payments,
    ) {}

    public function void(User $actor, ?Device $device, Purchase $purchase, string $reason, string $refundMethod = 'account'): Purchase
    {
        if (! $actor->can('purchases.void')) {
            throw new AuthorizationException('ليست لديك صلاحية إلغاء فواتير الشراء.');
        }
        if (blank($reason)) {
            throw new BusinessRuleException('سبب الإلغاء مطلوب.');
        }
        if (! in_array($refundMethod, ['cash', 'account'], true)) {
            throw new BusinessRuleException('طريقة الاسترداد غير صالحة.');
        }

        return DB::transaction(function () use ($actor, $device, $purchase, $reason, $refundMethod): Purchase {
            /** @var Purchase $purchase */
            $purchase = Purchase::query()->with(['items.product', 'supplier'])->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($purchase->isVoided()) {
                throw new BusinessRuleException("فاتورة الشراء {$purchase->purchase_no} ملغاة مسبقاً.");
            }

            $now = now();
            $label = "إلغاء فاتورة شراء {$purchase->purchase_no}";

            foreach ($purchase->items as $item) {
                $batch = StockBatch::query()->where('purchase_item_id', $item->id)->lockForUpdate()->first();

                $this->stock->post(
                    $item->product, StockMovementType::PurchaseVoid, Money::of($item->base_quantity)->negated(), $actor, $device,
                    (string) $item->landed_unit_cost, 'purchase_void', $purchase->id, $now, $reason, $batch?->id,
                );

                $batch?->forceFill(['remaining_qty' => '0', 'status' => 'depleted'])->save();
            }

            $this->ledger->postSupplier($purchase->supplier, LedgerSource::PurchaseVoid, $purchase->id, (string) $purchase->total, '0', $label, $actor, $device, $now);

            if ($refundMethod === 'cash') {
                foreach ($purchase->allocations()->with('payment')->get() as $allocation) {
                    $this->payments->refundFromSupplier(
                        $actor, $device, $purchase->supplier, (string) $allocation->amount, $allocation->payment->cash_account_id,
                        'purchase_void', $purchase->id, "استرداد - {$label}", $now,
                    );
                }
            }

            $purchase->forceFill([
                'status' => 'voided',
                'void_reason' => $reason,
                'voided_at' => $now,
                'voided_by' => $actor->id,
            ])->save();

            return $purchase->fresh(['items']);
        });
    }
}
