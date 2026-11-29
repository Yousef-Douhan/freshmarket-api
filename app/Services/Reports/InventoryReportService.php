<?php

namespace App\Services\Reports;

use App\Enums\WastageReason;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** تقارير المخزون: القيمة الحالية حسب الفئة، التالف والهدر، وتغيّر الأسعار. */
class InventoryReportService
{
    /** @return array{categories: list<array<string, mixed>>, totals: array<string, mixed>} */
    public function stockValue(int $branchId, ?int $categoryId = null): array
    {
        $qty = 'COALESCE(stock_levels.quantity, 0)';

        $rows = DB::table('products')
            ->leftJoin('stock_levels', fn ($j) => $j->on('stock_levels.product_id', '=', 'products.id')->where('stock_levels.branch_id', $branchId))
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('products.branch_id', $branchId)
            ->whereNull('products.deleted_at')
            ->where('products.is_active', true)
            ->when($categoryId !== null, fn ($q) => $q->where('products.category_id', $categoryId))
            ->groupBy('products.category_id', 'categories.name_ar')
            ->selectRaw("products.category_id, categories.name_ar,
                COUNT(*) AS products,
                SUM(CASE WHEN {$qty} > 0 THEN stock_levels.stock_value ELSE 0 END) AS stock_val,
                SUM(CASE WHEN {$qty} = 0 THEN 1 ELSE 0 END) AS out_of_stock,
                SUM(CASE WHEN {$qty} < 0 THEN 1 ELSE 0 END) AS negative,
                SUM(CASE WHEN products.min_stock_qty > 0 AND {$qty} > 0 AND {$qty} <= products.min_stock_qty THEN 1 ELSE 0 END) AS low")
            ->orderByRaw("stock_val DESC")
            ->get();

        $total = BigDecimal::zero();
        $counts = ['products' => 0, 'out_of_stock' => 0, 'negative' => 0, 'low' => 0];
        $out = [];
        foreach ($rows as $r) {
            $total = $total->plus(Money::of($r->stock_val));
            foreach (array_keys($counts) as $k) {
                $counts[$k] += (int) $r->{$k};
            }
            $out[] = [
                'category_id' => $r->category_id,
                'category_name_ar' => $r->name_ar,
                'products_count' => (int) $r->products,
                'stock_value' => Money::str(Money::of($r->stock_val)),
                'low_count' => (int) $r->low,
                'out_of_stock_count' => (int) $r->out_of_stock,
                'negative_count' => (int) $r->negative,
            ];
        }

        return [
            'categories' => $out,
            'totals' => [
                'products_count' => $counts['products'],
                'stock_value' => Money::str($total),
                'low_count' => $counts['low'],
                'out_of_stock_count' => $counts['out_of_stock'],
                'negative_count' => $counts['negative'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function wastage(int $branchId, ReportPeriod $period, ?int $productId = null): array
    {
        $base = DB::table('wastage_records')
            ->where('wastage_records.branch_id', $branchId)
            ->where('wastage_records.recorded_at', '>=', $period->startUtc())
            ->where('wastage_records.recorded_at', '<', $period->endUtc())
            ->when($productId !== null, fn ($q) => $q->where('wastage_records.product_id', $productId));

        $byReason = (clone $base)->groupBy('reason')
            ->selectRaw('reason, COUNT(*) AS records, SUM(total_cost) AS total')
            ->orderByRaw('SUM(total_cost) DESC')
            ->get()
            ->map(fn ($r) => [
                'reason' => $r->reason,
                'reason_ar' => WastageReason::from($r->reason)->labelAr(),
                'records_count' => (int) $r->records,
                'total_cost' => Money::str(Money::of($r->total)),
            ])->all();

        $byProduct = (clone $base)
            ->join('products', 'products.id', '=', 'wastage_records.product_id')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->groupBy('wastage_records.product_id', 'products.name_ar', 'units.code')
            ->selectRaw('wastage_records.product_id, products.name_ar, units.code AS unit_code, COUNT(*) AS records, SUM(wastage_records.quantity) AS qty, SUM(wastage_records.total_cost) AS total')
            ->orderByRaw('SUM(wastage_records.total_cost) DESC')
            ->get();

        $total = BigDecimal::zero();
        $products = [];
        foreach ($byProduct as $r) {
            $total = $total->plus(Money::of($r->total));
            $products[] = [
                'product_id' => $r->product_id,
                'product_name_ar' => $r->name_ar,
                'unit_code' => $r->unit_code,
                'records_count' => (int) $r->records,
                'quantity' => Money::str(Money::of($r->qty), 3),
                'total_cost' => Money::str(Money::of($r->total)),
            ];
        }

        // نسبة التالف من تكلفة المبيعات في نفس الفترة: مؤشر جودة الشراء والتخزين
        $cogs = Money::of(DB::table('sales')->where('branch_id', $branchId)->where('status', 'completed')
            ->where('sold_at', '>=', $period->startUtc())->where('sold_at', '<', $period->endUtc())->sum('cost_total'));

        return [
            'by_reason' => $byReason,
            'by_product' => $products,
            'totals' => [
                'total_cost' => Money::str($total),
                'percent_of_cost_of_sales' => $cogs->isZero() ? null : (string) $total->multipliedBy(100)->dividedBy($cogs, 2, RoundingMode::HalfUp),
            ],
        ];
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, int>} */
    public function priceChanges(int $branchId, ReportPeriod $period, ?int $productId = null, string $priceType = 'sale'): array
    {
        $rows = DB::table('price_history')
            ->join('product_units', 'product_units.id', '=', 'price_history.product_unit_id')
            ->join('products', 'products.id', '=', 'product_units.product_id')
            ->join('units', 'units.id', '=', 'product_units.unit_id')
            ->join('users', 'users.id', '=', 'price_history.changed_by')
            ->leftJoin('price_change_batches', 'price_change_batches.id', '=', 'price_history.batch_id')
            ->where('products.branch_id', $branchId)
            ->where('price_history.price_type', $priceType)
            ->whereNotNull('price_history.old_price') // أول سعر ليس تغييراً
            ->where('price_history.effective_from', '>=', $period->startUtc())
            ->where('price_history.effective_from', '<', $period->endUtc())
            ->when($productId !== null, fn ($q) => $q->where('products.id', $productId))
            ->orderByDesc('price_history.effective_from')
            ->orderByDesc('price_history.id')
            ->limit(1000)
            ->get([
                'price_history.id', 'products.id AS product_id', 'products.name_ar', 'units.code AS unit_code',
                'price_history.old_price', 'price_history.new_price', 'price_history.effective_from',
                'price_history.reason', 'users.name AS changed_by', 'price_change_batches.method',
            ]);

        $up = 0;
        $down = 0;
        $out = [];
        foreach ($rows as $r) {
            $old = Money::of($r->old_price);
            $new = Money::of($r->new_price);
            $change = $new->minus($old);
            if ($change->isPositive()) {
                $up++;
            } elseif ($change->isNegative()) {
                $down++;
            }

            $out[] = [
                'id' => $r->id,
                'product_id' => $r->product_id,
                'product_name_ar' => $r->name_ar,
                'unit_code' => $r->unit_code,
                'old_price' => Money::str($old),
                'new_price' => Money::str($new),
                'change' => Money::str($change),
                'change_percent' => $old->isZero() ? null : (string) $change->multipliedBy(100)->dividedBy($old, 2, RoundingMode::HalfUp),
                'method' => $r->method,
                'reason' => $r->reason,
                'changed_by' => $r->changed_by,
                'effective_from' => CarbonImmutable::parse($r->effective_from, 'UTC')->toIso8601ZuluString('millisecond'),
            ];
        }

        return ['rows' => $out, 'totals' => ['changes_count' => count($out), 'increases' => $up, 'decreases' => $down]];
    }
}
