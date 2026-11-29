<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use App\Enums\WastageReason;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\User;
use App\Models\WastageRecord;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * تسجيل التالف والهدر (UC-07): حركة مخزون خارجة بمتوسط التكلفة (أو بتكلفة محددة)،
 * وسجل في wastage_records بالسبب وقيمة الخسارة لتقرير التالف والأرباح والخسائر.
 */
class WastageService
{
    public function __construct(private readonly StockService $stock) {}

    public function record(
        User $actor,
        ?Device $device,
        Product $product,
        BigDecimal|string $quantity,
        WastageReason $reason,
        ?string $notes = null,
        ?int $batchId = null,
        BigDecimal|string|null $unitCost = null,
        ?int $saleReturnId = null,
        ?CarbonInterface $at = null,
        bool $authorize = true,
    ): WastageRecord {
        if ($authorize && ! $actor->can('stock.wastage')) {
            throw new AuthorizationException('ليست لديك صلاحية تسجيل التالف.');
        }

        $qty = Money::strict($quantity, 3, 'كمية التالف');
        if (! $qty->isPositive()) {
            throw new BusinessRuleException('كمية التالف يجب أن تكون أكبر من صفر.');
        }
        if ($product->branch_id !== $actor->branch_id) {
            throw new BusinessRuleException('المنتج ليس من هذا الفرع.');
        }

        $at ??= now();

        return DB::transaction(function () use ($actor, $device, $product, $qty, $reason, $notes, $batchId, $unitCost, $saleReturnId, $at): WastageRecord {
            if ($batchId !== null) {
                $batch = StockBatch::query()->where('product_id', $product->id)->lockForUpdate()->findOrFail($batchId);
                $remaining = Money::of($batch->remaining_qty)->minus($qty);
                if ($remaining->isNegative()) {
                    throw new BusinessRuleException("كمية التالف أكبر من المتبقي في الدفعة ({$batch->remaining_qty}).");
                }
                $batch->forceFill([
                    'remaining_qty' => (string) $remaining,
                    'status' => $remaining->isZero() ? ($reason === WastageReason::Expired ? 'expired' : 'depleted') : $batch->status,
                ])->save();
            }

            $movement = $this->stock->post(
                $product, StockMovementType::Wastage, $qty->negated(), $actor, $device,
                $unitCost, $saleReturnId !== null ? 'sale_return' : 'wastage', $saleReturnId, $at,
                $reason->labelAr().($notes ? " - {$notes}" : ''), $batchId,
            );

            return WastageRecord::create([
                'branch_id' => $product->branch_id,
                'device_id' => $device?->id,
                'product_id' => $product->id,
                'batch_id' => $batchId,
                'stock_movement_id' => $movement->id,
                'quantity' => (string) $qty,
                'reason' => $reason,
                'unit_cost' => (string) $movement->unit_cost,
                'total_cost' => Money::str(Money::of($movement->total_cost)->abs()),
                'notes' => $notes,
                'sale_return_id' => $saleReturnId,
                'recorded_at' => $at,
                'recorded_by' => $actor->id,
            ]);
        });
    }
}
