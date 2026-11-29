<?php

namespace App\Services\Inventory;

use App\Enums\DocumentType;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\StockLevel;
use App\Models\User;
use App\Services\Documents\DocumentNumberService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * الجرد الفعلي (UC-11): مسودة ← إدخال الكميات المعدودة ← اعتماد.
 *
 * الفرق يُحسب لحظة الاعتماد مقابل الرصيد في تلك اللحظة، لا لحظة البدء،
 * لأن البيع قد يستمر أثناء العد. لذلك يجب اعتماد الجرد فور انتهاء العد.
 * المنتجات التي لم يُدخل لها عدد (counted_qty = NULL) لا تُسوّى.
 */
class StockCountService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly DocumentNumberService $numbers,
    ) {}

    /** @param  list<int>|null  $productIds */
    public function start(User $actor, Device $device, string $scope = 'full', ?int $categoryId = null, ?array $productIds = null, ?string $notes = null): StockCount
    {
        $this->authorize($actor, 'stock.count', 'ليست لديك صلاحية الجرد.');

        if ($scope === 'category' && $categoryId === null) {
            throw new BusinessRuleException('اختر التصنيف المراد جرده.');
        }
        if ($scope === 'selected' && empty($productIds)) {
            throw new BusinessRuleException('اختر المنتجات المراد جردها.');
        }

        return DB::transaction(function () use ($actor, $device, $scope, $categoryId, $productIds, $notes): StockCount {
            $count = StockCount::create([
                'branch_id' => $actor->branch_id,
                'device_id' => $device->id,
                'count_no' => $this->numbers->next($device, DocumentType::StockCount, now()),
                'status' => 'draft',
                'scope' => $scope,
                'category_id' => $scope === 'category' ? $categoryId : null,
                'started_at' => now(),
                'started_by' => $actor->id,
                'notes' => $notes,
            ]);

            $products = Product::query()
                ->where('branch_id', $actor->branch_id)
                ->where('is_active', true)
                ->when($scope === 'category', fn ($q) => $q->where('category_id', $categoryId))
                ->when($scope === 'selected', fn ($q) => $q->whereIn('id', $productIds))
                ->orderBy('name_ar')
                ->get(['id']);

            $levels = StockLevel::query()->whereIn('product_id', $products->pluck('id'))->pluck('quantity', 'product_id');

            foreach ($products as $product) {
                StockCountItem::create([
                    'stock_count_id' => $count->id,
                    'product_id' => $product->id,
                    'expected_qty' => (string) ($levels[$product->id] ?? '0'),
                ]);
            }

            return $count->load('items.product');
        });
    }

    /** @param  array<int, string|null>  $counts  [product_id => counted_qty] */
    public function record(User $actor, StockCount $count, array $counts): StockCount
    {
        $this->authorize($actor, 'stock.count', 'ليست لديك صلاحية الجرد.');
        $this->ensureDraft($count);

        DB::transaction(function () use ($count, $counts): void {
            $items = $count->items()->whereIn('product_id', array_keys($counts))->get()->keyBy('product_id');

            foreach ($counts as $productId => $qty) {
                $item = $items->get($productId) ?? throw new BusinessRuleException("المنتج {$productId} ليس ضمن هذا الجرد.");
                $item->counted_qty = $qty === null ? null : (string) Money::strict($qty, 3, 'الكمية المعدودة');
                if ($item->counted_qty !== null && Money::of($item->counted_qty)->isNegative()) {
                    throw new BusinessRuleException('الكمية المعدودة لا يمكن أن تكون سالبة.');
                }
                $item->save();
            }
        });

        return $count->fresh('items.product');
    }

    public function approve(User $actor, ?Device $device, StockCount $count): StockCount
    {
        $this->authorize($actor, 'stock.approve_count', 'اعتماد الجرد للمدير فقط.');

        return DB::transaction(function () use ($actor, $device, $count): StockCount {
            $count = StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($count);

            $total = BigDecimal::zero();
            $now = now();

            foreach ($count->items()->with('product')->whereNotNull('counted_qty')->get() as $item) {
                $current = Money::of($this->stock->levelOf($item->product)->quantity);
                $difference = Money::of($item->counted_qty)->minus($current);
                $unitCost = $this->stock->currentCost($item->product);

                if (! $difference->isZero()) {
                    $this->stock->post(
                        $item->product, StockMovementType::CountAdjustment, $difference, $actor, $device,
                        $difference->isPositive() ? $unitCost : null, 'stock_count', $count->id, $now,
                        "جرد {$count->count_no}",
                    );
                }

                $value = Money::round2($difference->multipliedBy($unitCost));
                $total = $total->plus($value);

                $item->forceFill([
                    'expected_qty' => (string) $current,
                    'difference' => (string) $difference,
                    'unit_cost' => (string) $unitCost,
                    'difference_value' => Money::str($value),
                ])->save();
            }

            $count->forceFill([
                'status' => 'approved',
                'approved_at' => $now,
                'approved_by' => $actor->id,
                'difference_value' => Money::str($total),
            ])->save();

            return $count->fresh('items.product');
        });
    }

    public function cancel(User $actor, StockCount $count): StockCount
    {
        $this->authorize($actor, 'stock.count', 'ليست لديك صلاحية الجرد.');
        $this->ensureDraft($count);

        $count->forceFill(['status' => 'cancelled'])->save();

        return $count;
    }

    private function ensureDraft(StockCount $count): void
    {
        if (! $count->isDraft()) {
            throw new BusinessRuleException("الجرد {$count->count_no} لم يعد مسودة.");
        }
    }

    private function authorize(User $actor, string $permission, string $message): void
    {
        if (! $actor->can($permission)) {
            throw new AuthorizationException($message);
        }
    }
}
