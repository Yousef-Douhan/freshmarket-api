<?php

namespace App\Services\Reports;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * تقارير المبيعات: يومي، حسب المنتج (الأكثر والأقل مبيعاً)، وحسب الفئة.
 * المبيعات = الفواتير المكتملة (الملغاة مستبعدة) بتاريخ البيع، والمرتجعات بتاريخ الإرجاع.
 * الإيراد الصافي للبند = line_total − invoice_discount_share، والتكلفة من لقطة line_cost.
 */
class SalesReportService
{
    private const DAILY_KEYS = ['subtotal', 'discounts', 'sales_total', 'returns_total', 'net_sales', 'cost_of_sales', 'returns_cost', 'cogs', 'gross_profit'];

    /** @return array{days: list<array<string, mixed>>, totals: array<string, mixed>} */
    public function daily(int $branchId, ReportPeriod $period): array
    {
        $sales = DB::table('sales')
            ->where('branch_id', $branchId)
            ->where('status', 'completed')
            ->where('sold_at', '>=', $period->startUtc())
            ->where('sold_at', '<', $period->endUtc())
            ->selectRaw(ReportPeriod::hourBucket('sold_at').' AS h, COUNT(*) AS invoices, SUM(subtotal) AS subtotal, SUM(discount_amount) AS discounts, SUM(total) AS total, SUM(cost_total) AS cost')
            ->groupBy('h')
            ->get();

        $returns = DB::table('sale_returns')
            ->where('branch_id', $branchId)
            ->where('returned_at', '>=', $period->startUtc())
            ->where('returned_at', '<', $period->endUtc())
            ->selectRaw(ReportPeriod::hourBucket('returned_at').' AS h, COUNT(*) AS returns, SUM(total) AS total, SUM(cost_total) AS cost')
            ->groupBy('h')
            ->get();

        /** @var array<string, array{invoices: int, returns: int, sums: Sums}> $days */
        $days = [];
        foreach ($period->days() as $day) {
            $days[$day] = ['invoices' => 0, 'returns' => 0, 'sums' => new Sums(self::DAILY_KEYS)];
        }

        foreach ($sales as $row) {
            $d = &$days[$period->localDay($row->h)];
            $d['invoices'] += (int) $row->invoices;
            $d['sums']->add('subtotal', $row->subtotal)->add('discounts', $row->discounts)
                ->add('sales_total', $row->total)->add('cost_of_sales', $row->cost);
            unset($d);
        }
        foreach ($returns as $row) {
            $d = &$days[$period->localDay($row->h)];
            $d['returns'] += (int) $row->returns;
            $d['sums']->add('returns_total', $row->total)->add('returns_cost', $row->cost);
            unset($d);
        }

        $totals = new Sums(self::DAILY_KEYS);
        $invoices = 0;
        $returnsCount = 0;
        $out = [];

        foreach ($days as $day => $d) {
            $s = $this->finishDay($d['sums']);
            foreach (self::DAILY_KEYS as $k) {
                $totals->add($k, $s->get($k));
            }
            $invoices += $d['invoices'];
            $returnsCount += $d['returns'];

            $out[] = ['date' => $day, 'invoices_count' => $d['invoices'], 'returns_count' => $d['returns'], ...$s->toStrings(),
                'average_invoice' => $this->average($s->get('sales_total'), $d['invoices'])];
        }

        return [
            'days' => $out,
            'totals' => ['invoices_count' => $invoices, 'returns_count' => $returnsCount, ...$totals->toStrings(),
                'average_invoice' => $this->average($totals->get('sales_total'), $invoices)],
        ];
    }

    /**
     * @param  'revenue'|'quantity'|'profit'  $sort
     * @return array{rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function byProduct(int $branchId, ReportPeriod $period, string $sort = 'revenue', string $direction = 'desc', ?int $categoryId = null, int $limit = 100): array
    {
        $rows = $this->productLines($branchId, $period, $categoryId);

        usort($rows, function (array $a, array $b) use ($sort, $direction): int {
            $cmp = $a[$sort]->compareTo($b[$sort]) ?: strcmp($a['name_ar'], $b['name_ar']);

            return $direction === 'asc' ? $cmp : -$cmp;
        });

        $totals = new Sums(['revenue', 'cogs', 'profit']);
        foreach ($rows as $r) {
            $totals->add('revenue', $r['revenue'])->add('cogs', $r['cogs'])->add('profit', $r['profit']);
        }

        return [
            'rows' => array_map(fn (array $r) => $this->formatLine($r), array_slice($rows, 0, $limit)),
            'totals' => $totals->toStrings(),
        ];
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, string>} */
    public function byCategory(int $branchId, ReportPeriod $period): array
    {
        $groups = [];
        foreach ($this->productLines($branchId, $period) as $line) {
            $key = $line['category_id'];
            $groups[$key] ??= ['category_id' => $key, 'name_ar' => $line['category_name_ar'], 'products' => 0,
                'quantity' => BigDecimal::zero(), 'revenue' => BigDecimal::zero(), 'cogs' => BigDecimal::zero(), 'profit' => BigDecimal::zero()];
            $groups[$key]['products']++;
            foreach (['revenue', 'cogs', 'profit'] as $k) {
                $groups[$key][$k] = $groups[$key][$k]->plus($line[$k]);
            }
        }

        usort($groups, fn (array $a, array $b) => $b['revenue']->compareTo($a['revenue']));

        $totals = new Sums(['revenue', 'cogs', 'profit']);
        $out = [];
        foreach ($groups as $g) {
            $totals->add('revenue', $g['revenue'])->add('cogs', $g['cogs'])->add('profit', $g['profit']);
            $out[] = [
                'category_id' => $g['category_id'],
                'category_name_ar' => $g['name_ar'],
                'products_count' => $g['products'],
                'revenue' => Money::str($g['revenue']),
                'cogs' => Money::str($g['cogs']),
                'profit' => Money::str($g['profit']),
                'margin_percent' => $this->margin($g['profit'], $g['revenue']),
            ];
        }

        $grand = $totals->get('revenue');
        foreach ($out as &$row) {
            $row['share_percent'] = $grand->isZero() ? '0.00'
                : (string) Money::of($row['revenue'])->multipliedBy(100)->dividedBy($grand, 2, RoundingMode::HalfUp);
        }
        unset($row);

        return ['rows' => $out, 'totals' => $totals->toStrings()];
    }

    /**
     * صافي حركة كل منتج في الفترة: المبيعات ناقص المرتجعات.
     *
     * @return list<array<string, mixed>>
     */
    private function productLines(int $branchId, ReportPeriod $period, ?int $categoryId = null): array
    {
        $sold = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.branch_id', $branchId)
            ->where('sales.status', 'completed')
            ->where('sales.sold_at', '>=', $period->startUtc())
            ->where('sales.sold_at', '<', $period->endUtc())
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id, SUM(sale_items.base_quantity) AS qty, SUM(sale_items.line_total - sale_items.invoice_discount_share) AS revenue, SUM(sale_items.line_cost) AS cost, COUNT(DISTINCT sales.id) AS invoices')
            ->get()->keyBy('product_id');

        $returned = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->where('sale_returns.branch_id', $branchId)
            ->where('sale_returns.returned_at', '>=', $period->startUtc())
            ->where('sale_returns.returned_at', '<', $period->endUtc())
            ->groupBy('sale_return_items.product_id')
            ->selectRaw('sale_return_items.product_id, SUM(sale_return_items.base_quantity) AS qty, SUM(sale_return_items.line_total) AS revenue, SUM(sale_return_items.line_cost) AS cost')
            ->get()->keyBy('product_id');

        $ids = $sold->keys()->merge($returned->keys())->unique()->all();
        if ($ids === []) {
            return [];
        }

        $products = DB::table('products')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoin('units', 'units.id', '=', 'products.base_unit_id')
            ->whereIn('products.id', $ids)
            ->when($categoryId !== null, fn ($q) => $q->where('products.category_id', $categoryId))
            ->get(['products.id', 'products.name_ar', 'products.category_id', 'categories.name_ar AS category_name_ar', 'units.code AS unit_code']);

        $lines = [];
        foreach ($products as $p) {
            $s = $sold->get($p->id);
            $r = $returned->get($p->id);

            $qty = Money::of($s->qty ?? null)->minus(Money::of($r->qty ?? null));
            $revenue = Money::of($s->revenue ?? null)->minus(Money::of($r->revenue ?? null));
            $cogs = Money::of($s->cost ?? null)->minus(Money::of($r->cost ?? null));

            $lines[] = [
                'product_id' => $p->id,
                'name_ar' => $p->name_ar,
                'category_id' => $p->category_id,
                'category_name_ar' => $p->category_name_ar,
                'unit_code' => $p->unit_code,
                'invoices' => (int) ($s->invoices ?? 0),
                'quantity' => $qty,
                'returned_quantity' => Money::of($r->qty ?? null),
                'revenue' => $revenue,
                'cogs' => $cogs,
                'profit' => $revenue->minus($cogs),
            ];
        }

        return $lines;
    }

    /** @param array<string, mixed> $r */
    private function formatLine(array $r): array
    {
        return [
            'product_id' => $r['product_id'],
            'product_name_ar' => $r['name_ar'],
            'category_name_ar' => $r['category_name_ar'],
            'unit_code' => $r['unit_code'],
            'invoices_count' => $r['invoices'],
            'quantity' => Money::str($r['quantity'], 3),
            'returned_quantity' => Money::str($r['returned_quantity'], 3),
            'revenue' => Money::str($r['revenue']),
            'cogs' => Money::str($r['cogs']),
            'profit' => Money::str($r['profit']),
            'margin_percent' => $this->margin($r['profit'], $r['revenue']),
        ];
    }

    private function finishDay(Sums $s): Sums
    {
        $net = $s->get('sales_total')->minus($s->get('returns_total'));
        $cogs = $s->get('cost_of_sales')->minus($s->get('returns_cost'));

        return $s->add('net_sales', $net)->add('cogs', $cogs)->add('gross_profit', $net->minus($cogs));
    }

    private function average(BigDecimal $total, int $count): string
    {
        return $count === 0 ? '0.00' : (string) $total->dividedBy($count, 2, RoundingMode::HalfUp);
    }

    private function margin(BigDecimal $profit, BigDecimal $revenue): ?string
    {
        return $revenue->isZero() ? null : (string) $profit->multipliedBy(100)->dividedBy($revenue, 2, RoundingMode::HalfUp);
    }
}
