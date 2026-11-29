<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Money;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * تسوية يدوية: «الكمية الصحيحة الآن هي X». الفرق يُسجَّل حركةً بسبب إلزامي.
 * الزيادة تدخل بالتكلفة الحالية حتى لا يتغير المتوسط بلا سبب.
 */
class StockAdjustmentService
{
    public function __construct(private readonly StockService $stock) {}

    public function setQuantity(User $actor, ?Device $device, Product $product, string $newQuantity, string $reason): ?StockMovement
    {
        if (! $actor->can('stock.adjust')) {
            throw new AuthorizationException('ليست لديك صلاحية تسوية المخزون.');
        }
        if (blank($reason)) {
            throw new BusinessRuleException('سبب التسوية مطلوب.');
        }

        $target = Money::strict($newQuantity, 3, 'الكمية');
        if ($target->isNegative()) {
            throw new BusinessRuleException('الكمية لا يمكن أن تكون سالبة.');
        }

        return DB::transaction(function () use ($actor, $device, $product, $target, $reason): ?StockMovement {
            $current = Money::of($this->stock->levelOf($product)->quantity);
            $difference = $target->minus($current)->toScale(3, RoundingMode::HalfUp);

            if ($difference->isZero()) {
                return null;
            }

            return $this->stock->post(
                $product, StockMovementType::ManualAdjustment, $difference, $actor, $device,
                $difference->isPositive() ? $this->stock->currentCost($product) : null,
                'adjustment', null, now(), $reason,
            );
        });
    }
}
