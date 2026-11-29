<?php

namespace App\Services\Pricing;

use App\Enums\PriceType;
use App\Models\ProductUnit;
use Illuminate\Support\Collection;
use App\Exceptions\BusinessRuleException;

/**
 * معاينة التحديث الجماعي قبل الحفظ (شاشة «أسعار اليوم»).
 * لا تكتب شيئاً: تعيد السعر الحالي والمقترح والهامش لكل وحدة،
 * ثم يرسل التطبيق السطور التي وافق عليها المدير إلى PriceService::apply().
 */
class PricePreviewService
{
    public const METHOD_PERCENT = 'percent';
    public const METHOD_AMOUNT = 'amount';
    public const METHOD_COST_MARGIN = 'cost_margin';

    /**
     * @param  list<int>|null  $productUnitIds
     * @return Collection<int, array<string, mixed>>
     */
    public function preview(
        int $branchId,
        PriceType $type,
        string $method,
        string $value,
        string $roundStep = '0.01',
        ?int $categoryId = null,
        ?array $productUnitIds = null,
    ): Collection {
        if ($method === self::METHOD_COST_MARGIN && $type !== PriceType::Sale) {
            throw new BusinessRuleException('الهامش على التكلفة يُطبق على سعر البيع فقط.');
        }

        $column = $type === PriceType::Sale ? 'sale_price' : 'purchase_price';

        return ProductUnit::query()
            ->with(['product:id,name_ar,name_en,category_id', 'unit:id,code,name_ar'])
            ->where('is_active', true)
            ->whereHas('product', function ($q) use ($branchId, $categoryId): void {
                $q->where('branch_id', $branchId)->where('is_active', true);
                if ($categoryId !== null) {
                    $q->where('category_id', $categoryId);
                }
            })
            ->when($productUnitIds !== null, fn ($q) => $q->whereIn('id', $productUnitIds))
            ->orderBy('product_id')
            ->get()
            ->map(function (ProductUnit $unit) use ($column, $method, $value, $roundStep): array {
                $current = (string) $unit->{$column};
                $proposed = match ($method) {
                    self::METHOD_PERCENT => PriceAdjuster::byPercent($current, $value, $roundStep),
                    self::METHOD_AMOUNT => PriceAdjuster::byAmount($current, $value, $roundStep),
                    self::METHOD_COST_MARGIN => PriceAdjuster::fromCostMargin((string) $unit->purchase_price, $value, $roundStep),
                    default => throw new BusinessRuleException("طريقة غير معروفة: {$method}"),
                };

                return [
                    'product_unit_id' => $unit->id,
                    'product_name_ar' => $unit->product->name_ar,
                    'product_name_en' => $unit->product->name_en,
                    'unit_code' => $unit->unit->code,
                    'purchase_price' => (string) $unit->purchase_price,
                    'current_price' => $current,
                    'proposed_price' => $proposed,
                    'changed' => $proposed !== $current,
                    'margin_percent' => $column === 'sale_price'
                        ? PriceAdjuster::marginPercent($proposed, (string) $unit->purchase_price)
                        : null,
                ];
            })
            ->values();
    }
}
