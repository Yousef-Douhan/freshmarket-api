<?php

namespace App\Services\Pricing;

use App\Enums\PriceChangeMethod;
use App\Enums\PriceType;
use App\Exceptions\NoPriceChangesException;
use App\Models\Device;
use App\Models\PriceChangeBatch;
use App\Models\PriceHistory;
use App\Models\ProductUnit;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * المكان الوحيد الذي يغيّر الأسعار.
 *
 * القواعد (القسم 9 في وثيقة التحليل):
 * - السعر المعتمد هو السطر المفتوح في price_history، و product_units مجرد نسخة سريعة منه.
 * - تغيير السعر = إغلاق السطر المفتوح + فتح سطر جديد، في Transaction واحدة.
 * - لا يُعدَّل سعر قديم ولا يُحذف أبداً.
 * - كل عملية حفظ = دفعة واحدة (price_change_batches) تضم كل سطورها.
 */
class PriceService
{
    /**
     * @param  list<PriceChangeItem>  $items
     *
     * @throws AuthorizationException إذا لم يملك المستخدم صلاحية prices.update
     * @throws InvalidArgumentException إذا كان سعر غير صالح أو تكرر سطر
     * @throws ModelNotFoundException إذا لم توجد وحدة منتج
     * @throws NoPriceChangesException إذا كانت كل الأسعار مساوية للحالية
     */
    public function apply(
        User $actor,
        array $items,
        PriceChangeMethod $method = PriceChangeMethod::Single,
        ?string $reason = null,
        ?Device $device = null,
        ?string $methodValue = null,
    ): PriceChangeBatch {
        if (! $actor->can('prices.update')) {
            throw new AuthorizationException('ليست لديك صلاحية تغيير الأسعار.');
        }

        $prices = $this->validateItems($items);

        return DB::transaction(function () use ($actor, $items, $prices, $method, $reason, $device, $methodValue): PriceChangeBatch {
            $now = now();

            // قفل الوحدات بترتيب ثابت (حسب id) لتجنب Deadlock بين عمليتين متزامنتين
            $unitIds = collect($items)->pluck('productUnitId')->unique()->sort()->values();
            $units = ProductUnit::query()
                ->whereIn('id', $unitIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $missing = $unitIds->diff($units->keys());
            if ($missing->isNotEmpty()) {
                throw (new ModelNotFoundException)->setModel(ProductUnit::class, $missing->all());
            }

            $batch = PriceChangeBatch::create([
                'branch_id' => $actor->branch_id,
                'user_id' => $actor->id,
                'device_id' => $device?->id,
                'method' => $method,
                'method_value' => $methodValue,
                'reason' => $reason,
                'items_count' => 0,
            ]);

            $changed = 0;

            foreach ($items as $index => $item) {
                $unit = $units->get($item->productUnitId);
                $newPrice = $prices[$index];

                $open = PriceHistory::query()
                    ->where('product_unit_id', $unit->id)
                    ->where('price_type', $item->type->value)
                    ->whereNull('effective_to')
                    ->lockForUpdate()
                    ->first();

                if ($open !== null && BigDecimal::of($open->new_price)->isEqualTo($newPrice)) {
                    continue; // السعر لم يتغير: لا سطر جديد
                }

                if ($open !== null) {
                    $open->effective_to = $now;
                    $open->save();
                }

                PriceHistory::create([
                    'product_unit_id' => $unit->id,
                    'batch_id' => $batch->id,
                    'price_type' => $item->type,
                    'old_price' => $open?->new_price,
                    'new_price' => (string) $newPrice,
                    'effective_from' => $now,
                    'changed_by' => $actor->id,
                    'device_id' => $device?->id,
                    'reason' => $reason,
                ]);

                $unit->forceFill([
                    $this->cacheColumn($item->type) => (string) $newPrice,
                    'price_updated_at' => $now,
                    'version' => $unit->version + 1,
                ])->save();

                $changed++;
            }

            if ($changed === 0) {
                // يُلغي الـ Transaction كاملة، فلا تبقى دفعة فارغة
                throw new NoPriceChangesException;
            }

            $batch->update(['items_count' => $changed]);

            return $batch->load('items');
        });
    }

    /** السعر الساري الآن، أو null إن لم يُحدَّد سعر بعد. */
    public function currentPrice(ProductUnit $unit, PriceType $type): ?string
    {
        return $unit->priceHistory()
            ->where('price_type', $type->value)
            ->whereNull('effective_to')
            ->value('new_price');
    }

    /** السعر الذي كان سارياً في لحظة معينة (لتقارير تغيّر الأسعار والتدقيق). */
    public function priceAt(ProductUnit $unit, PriceType $type, DateTimeInterface $moment): ?string
    {
        return $unit->priceHistory()
            ->effectiveAt($type, $moment)
            ->value('new_price');
    }

    /**
     * يتحقق من كل السطور قبل فتح أي Transaction.
     *
     * @param  list<PriceChangeItem>  $items
     * @return array<int, BigDecimal> السعر بعد التحقق لكل سطر بنفس الفهرس
     */
    private function validateItems(array $items): array
    {
        if ($items === []) {
            throw new InvalidArgumentException('لا توجد أسعار لتغييرها.');
        }

        $seen = [];
        $prices = [];

        foreach ($items as $index => $item) {
            if (! $item instanceof PriceChangeItem) {
                throw new InvalidArgumentException('كل سطر يجب أن يكون من نوع PriceChangeItem.');
            }

            $key = $item->productUnitId.':'.$item->type->value;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException("الوحدة {$item->productUnitId} مكررة لنفس نوع السعر.");
            }
            $seen[$key] = true;

            try {
                // toScale بدون تقريب: سعر بثلاث منازل عشرية خطأ إدخال وليس شيئاً نقرّبه بصمت
                $price = BigDecimal::of($item->newPrice)->toScale(2);
            } catch (MathException) {
                throw new InvalidArgumentException("السعر \"{$item->newPrice}\" غير صالح (رقم بمنزلتين عشريتين كحد أقصى).");
            }

            if ($price->isNegative()) {
                throw new InvalidArgumentException('السعر لا يمكن أن يكون سالباً.');
            }

            $prices[$index] = $price;
        }

        return $prices;
    }

    private function cacheColumn(PriceType $type): string
    {
        return match ($type) {
            PriceType::Sale => 'sale_price',
            PriceType::Purchase => 'purchase_price',
        };
    }
}
