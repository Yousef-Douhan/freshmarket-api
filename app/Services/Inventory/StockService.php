<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * المكان الوحيد الذي يغيّر المخزون. كل تغيير = حركة في stock_movements + تحديث stock_levels.
 *
 * التكلفة بالمتوسط المرجّح المتحرك (القسم 8.2 في وثيقة التحليل):
 * - الدخول بتكلفة معروفة يعيد حساب المتوسط.
 * - الخروج يُسجَّل بالمتوسط الحالي ولا يغيّره.
 * - إذا كان الرصيد صفراً أو سالباً، يأخذ أول دخول تكلفته كمتوسط جديد.
 */
class StockService
{
    public function __construct(private readonly StockAlertService $alerts) {}

    /**
     * @param  BigDecimal|string  $quantity  موجبة = دخول، سالبة = خروج، بالوحدة الأساسية
     * @param  BigDecimal|string|null  $unitCost  إلزامية للدخول؛ للخروج اختيارية (الافتراضي: المتوسط الحالي)
     */
    public function post(
        Product $product,
        StockMovementType $type,
        BigDecimal|string $quantity,
        User $actor,
        ?Device $device = null,
        BigDecimal|string|null $unitCost = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?CarbonInterface $movedAt = null,
        ?string $reason = null,
        ?int $batchId = null,
    ): StockMovement {
        $qty = Money::of($quantity)->toScale(3, RoundingMode::HalfUp);

        if ($qty->isZero()) {
            throw new BusinessRuleException('كمية حركة المخزون لا يمكن أن تكون صفراً.');
        }

        if ($qty->isPositive() && $unitCost === null) {
            throw new BusinessRuleException('تكلفة الوحدة مطلوبة عند إدخال كمية للمخزون.');
        }

        return DB::transaction(function () use ($product, $type, $qty, $actor, $device, $unitCost, $sourceType, $sourceId, $movedAt, $reason, $batchId): StockMovement {
            $level = $this->lockLevel($product);
            $oldQty = Money::of($level->quantity);
            $oldAvg = Money::of($level->avg_cost);

            if ($qty->isPositive()) {
                $cost = Money::of($unitCost)->toScale(4, RoundingMode::HalfUp);
                $newAvg = $oldQty->isPositive()
                    ? $oldQty->multipliedBy($oldAvg)->plus($qty->multipliedBy($cost))
                        ->dividedBy($oldQty->plus($qty), 4, RoundingMode::HalfUp)
                    : $cost;
            } else {
                $cost = $unitCost !== null
                    ? Money::of($unitCost)->toScale(4, RoundingMode::HalfUp)
                    : ($oldAvg->isPositive() ? $oldAvg : $this->fallbackCost($product));
                $newAvg = $oldAvg->isPositive() ? $oldAvg : $cost;
            }

            $newQty = $oldQty->plus($qty);

            $movement = StockMovement::create([
                'branch_id' => $product->branch_id,
                'product_id' => $product->id,
                'batch_id' => $batchId,
                'movement_type' => $type,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'quantity' => (string) $qty,
                'unit_cost' => (string) $cost,
                'total_cost' => Money::str($qty->multipliedBy($cost)),
                'qty_after' => (string) $newQty,
                'avg_cost_after' => (string) $newAvg,
                'moved_at' => $movedAt ?? now(),
                'reason' => $reason,
                'device_id' => $device?->id,
                'created_by' => $actor->id,
            ]);

            $level->forceFill([
                'quantity' => (string) $newQty,
                'avg_cost' => (string) $newAvg,
                'stock_value' => $newQty->isPositive() ? Money::str($newQty->multipliedBy($newAvg)) : '0.00',
                'last_movement_id' => $movement->id,
            ])->save();

            if ($qty->isNegative()) {
                $this->alerts->afterMovement($product, $oldQty, $newQty);
            }

            return $movement;
        });
    }

    public function levelOf(Product $product): StockLevel
    {
        return StockLevel::query()->firstOrNew(
            ['branch_id' => $product->branch_id, 'product_id' => $product->id],
            ['quantity' => '0', 'avg_cost' => '0', 'stock_value' => '0'],
        );
    }

    /** يقفل صف الرصيد (وينشئه إن لم يوجد) حتى لا تتداخل حركتان على نفس المنتج. */
    private function lockLevel(Product $product): StockLevel
    {
        $now = now()->format('Y-m-d H:i:s.v');

        DB::table('stock_levels')->insertOrIgnore([
            'branch_id' => $product->branch_id,
            'product_id' => $product->id,
            'quantity' => 0,
            'avg_cost' => 0,
            'stock_value' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return StockLevel::query()
            ->where('branch_id', $product->branch_id)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** التكلفة الحالية للوحدة الأساسية: المتوسط المرجّح، أو سعر الشراء إن لم يكن هناك متوسط. */
    public function currentCost(Product $product): BigDecimal
    {
        $avg = Money::of($this->levelOf($product)->avg_cost);

        return $avg->isPositive() ? $avg->toScale(4, RoundingMode::HalfUp) : $this->fallbackCost($product);
    }

    /** لا توجد تكلفة معروفة (بيع قبل أي شراء): نستخدم سعر الشراء الحالي للوحدة الأساسية. */
    private function fallbackCost(Product $product): BigDecimal
    {
        $price = ProductUnit::query()
            ->where('product_id', $product->id)
            ->where('unit_id', $product->base_unit_id)
            ->value('purchase_price');

        return Money::of($price)->toScale(4, RoundingMode::HalfUp);
    }
}
