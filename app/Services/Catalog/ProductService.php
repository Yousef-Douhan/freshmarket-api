<?php

namespace App\Services\Catalog;

use App\Enums\PriceChangeMethod;
use App\Enums\PriceType;
use App\Models\Device;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\User;
use App\Services\Pricing\PriceChangeItem;
use App\Services\Pricing\PriceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * إنشاء المنتجات وتعديلها مع وحداتها.
 * الأسعار الأولية تمر عبر PriceService حتى تُسجَّل في السجل التاريخي من أول لحظة.
 * تغيير السعر لاحقاً لا يكون من هنا أبداً، بل من PriceService مباشرة.
 */
class ProductService
{
    public function __construct(private readonly PriceService $prices) {}

    /**
     * @param  array<string, mixed>  $data  بيانات المنتج بعد التحقق، ومعها units[]
     */
    public function create(User $actor, array $data, ?Device $device = null): Product
    {
        return DB::transaction(function () use ($actor, $data, $device): Product {
            $product = Product::create([
                ...collect($data)->except('units')->all(),
                'branch_id' => $actor->branch_id,
                'sku' => $data['sku'] ?? $this->generateSku($actor->branch_id),
                'min_stock_qty' => $data['min_stock_qty'] ?? 0,
                'created_by' => $actor->id,
            ]);

            $units = $this->normalizeDefaults($data['units'], (int) $data['base_unit_id']);
            $priceItems = [];

            foreach ($units as $unitData) {
                $unit = $product->units()->create(
                    collect($unitData)->only(['unit_id', 'conversion_factor', 'barcode', 'is_default_sale', 'is_default_purchase'])->all()
                );

                $priceItems = [...$priceItems, ...$this->priceItemsFor($unit, $unitData)];
            }

            if ($priceItems !== []) {
                $this->prices->apply($actor, $priceItems, PriceChangeMethod::Single, 'السعر الأولي', $device);
            }

            // fresh() يقرأ القيم الافتراضية من قاعدة البيانات (version, is_active...) قبل إرجاعها
            return $product->fresh(['category', 'baseUnit', 'units.unit']);
        });
    }

    /**
     * تعديل بيانات المنتج، وإضافة وحدات جديدة أو تعديل الموجودة.
     * الوحدات لا تُحذف (قد تكون مستخدمة في فواتير) بل تُعطَّل بـ is_active = false.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Product $product, array $data, ?Device $device = null): Product
    {
        return DB::transaction(function () use ($actor, $product, $data, $device): Product {
            $product->fill(collect($data)->except('units')->all());
            $product->version++;
            $product->save();

            if (isset($data['units'])) {
                $priceItems = [];

                foreach ($data['units'] as $unitData) {
                    $attributes = collect($unitData)
                        ->only(['conversion_factor', 'barcode', 'is_default_sale', 'is_default_purchase', 'is_active'])
                        ->all();

                    $unit = $product->units()->firstOrNew(['unit_id' => $unitData['unit_id']]);
                    $isNew = ! $unit->exists;
                    $unit->fill($attributes);
                    if (! $isNew && $unit->isDirty()) {
                        $unit->version++;
                    }
                    $unit->save();

                    // سعر لوحدة جديدة فقط؛ تغيير سعر وحدة قائمة يكون من شاشة الأسعار
                    if ($isNew) {
                        $priceItems = [...$priceItems, ...$this->priceItemsFor($unit, $unitData)];
                    }
                }

                $this->ensureSingleDefault($product);

                if ($priceItems !== []) {
                    $this->prices->apply($actor, $priceItems, PriceChangeMethod::Single, 'السعر الأولي', $device);
                }
            }

            return $product->fresh(['category', 'baseUnit', 'units.unit']);
        });
    }

    /** @return list<PriceChangeItem> */
    private function priceItemsFor(ProductUnit $unit, array $unitData): array
    {
        $items = [];

        if (isset($unitData['sale_price']) && $unitData['sale_price'] !== '') {
            $items[] = new PriceChangeItem($unit->id, PriceType::Sale, (string) $unitData['sale_price']);
        }

        if (isset($unitData['purchase_price']) && $unitData['purchase_price'] !== '') {
            $items[] = new PriceChangeItem($unit->id, PriceType::Purchase, (string) $unitData['purchase_price']);
        }

        return $items;
    }

    /** إن لم تُحدَّد وحدة بيع افتراضية، تصبح الوحدة الأساسية هي الافتراضية. */
    private function normalizeDefaults(array $units, int $baseUnitId): array
    {
        $hasDefault = collect($units)->contains(fn ($u) => ! empty($u['is_default_sale']));
        $hasDefaultPurchase = collect($units)->contains(fn ($u) => ! empty($u['is_default_purchase']));

        return collect($units)->map(function (array $u) use ($hasDefault, $hasDefaultPurchase, $baseUnitId): array {
            $isBase = (int) $u['unit_id'] === $baseUnitId;
            $u['is_default_sale'] = $hasDefault ? (bool) ($u['is_default_sale'] ?? false) : $isBase;
            $u['is_default_purchase'] = $hasDefaultPurchase ? (bool) ($u['is_default_purchase'] ?? false) : $isBase;

            return $u;
        })->all();
    }

    private function ensureSingleDefault(Product $product): void
    {
        foreach (['is_default_sale', 'is_default_purchase'] as $flag) {
            $defaults = $product->units()->where($flag, true)->orderByDesc('updated_at')->pluck('id');

            if ($defaults->count() > 1) {
                $product->units()->whereIn('id', $defaults->slice(1))->update([$flag => false]);
            }

            if ($defaults->isEmpty()) {
                $product->units()->where('unit_id', $product->base_unit_id)->update([$flag => true]);
            }
        }
    }

    private function generateSku(int $branchId): string
    {
        do {
            $sku = 'P-'.Str::upper(Str::random(6));
        } while (Product::withTrashed()->where('branch_id', $branchId)->where('sku', $sku)->exists());

        return $sku;
    }
}
