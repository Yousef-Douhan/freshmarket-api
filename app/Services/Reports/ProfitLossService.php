<?php

namespace App\Services\Reports;

use App\Enums\CashMovementType;
use App\Enums\StockMovementType;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * الأرباح والخسائر لأي فترة (القسم 8.3 من وثيقة التحليل)، على أساس الاستحقاق:
 *
 *   صافي المبيعات   = المبيعات − المرتجعات
 *   COGS            = تكلفة المبيعات − تكلفة المرتجعات
 *   الربح الإجمالي  = صافي المبيعات − COGS
 *   صافي الربح      = الربح الإجمالي − التالف ± فروقات الجرد والتسويات − المصروفات ± فروقات الصندوق
 *
 * سحب المالك يظهر للمعلومة فقط ولا يُخصم من الربح. الأرصدة (مخزون، ذمم) لحظية وليست للفترة.
 */
class ProfitLossService
{
    public function __construct(private readonly BalancesReportService $balances) {}

    /** @return array<string, mixed> */
    public function compute(int $branchId, ReportPeriod $period, bool $withBalances = true): array
    {
        $sales = DB::table('sales')
            ->where('branch_id', $branchId)->where('status', 'completed')
            ->where('sold_at', '>=', $period->startUtc())->where('sold_at', '<', $period->endUtc())
            ->selectRaw('COUNT(*) AS invoices, SUM(subtotal) AS subtotal, SUM(discount_amount) AS discounts, SUM(total) AS total, SUM(cost_total) AS cost')
            ->first();

        $returns = DB::table('sale_returns')
            ->where('branch_id', $branchId)
            ->where('returned_at', '>=', $period->startUtc())->where('returned_at', '<', $period->endUtc())
            ->selectRaw('SUM(total) AS total, SUM(cost_total) AS cost')
            ->first();

        $wastage = Money::of(DB::table('wastage_records')
            ->where('branch_id', $branchId)
            ->where('recorded_at', '>=', $period->startUtc())->where('recorded_at', '<', $period->endUtc())
            ->sum('total_cost'));

        // total_cost بإشارة الكمية: موجب = زيادة (ربح)، سالب = عجز (خسارة)
        $stockDiffs = DB::table('stock_movements')
            ->where('branch_id', $branchId)
            ->whereIn('movement_type', [StockMovementType::CountAdjustment->value, StockMovementType::ManualAdjustment->value])
            ->where('moved_at', '>=', $period->startUtc())->where('moved_at', '<', $period->endUtc())
            ->groupBy('movement_type')
            ->selectRaw('movement_type, SUM(total_cost) AS total')
            ->pluck('total', 'movement_type');

        $expensesByCategory = DB::table('expenses')
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->where('expenses.branch_id', $branchId)->where('expenses.status', 'posted')
            ->whereBetween('expenses.expense_date', [$period->from->toDateString(), $period->to->toDateString()])
            ->groupBy('expenses.expense_category_id', 'expense_categories.name_ar')
            ->orderByRaw('SUM(expenses.amount) DESC')
            ->selectRaw('expenses.expense_category_id AS category_id, expense_categories.name_ar, COUNT(*) AS count, SUM(expenses.amount) AS total')
            ->get();

        $cash = DB::table('cash_movements')
            ->where('branch_id', $branchId)
            ->whereIn('movement_type', [CashMovementType::ShiftDifference->value, CashMovementType::OwnerDraw->value])
            ->where('moved_at', '>=', $period->startUtc())->where('moved_at', '<', $period->endUtc())
            ->groupBy('movement_type', 'direction')
            ->selectRaw('movement_type, direction, SUM(amount) AS total')
            ->get();

        $salesTotal = Money::of($sales->total);
        $returnsTotal = Money::of($returns->total);
        $netSales = $salesTotal->minus($returnsTotal);
        $cogs = Money::of($sales->cost)->minus(Money::of($returns->cost));
        $grossProfit = $netSales->minus($cogs);

        $countDiff = Money::of($stockDiffs[StockMovementType::CountAdjustment->value] ?? null);
        $manualDiff = Money::of($stockDiffs[StockMovementType::ManualAdjustment->value] ?? null);

        $expenses = BigDecimal::zero();
        foreach ($expensesByCategory as $row) {
            $expenses = $expenses->plus(Money::of($row->total));
        }

        $cashDiff = BigDecimal::zero();
        $ownerDraws = BigDecimal::zero();
        foreach ($cash as $row) {
            $amount = Money::of($row->total);
            if ($row->movement_type === CashMovementType::OwnerDraw->value) {
                $ownerDraws = $row->direction === 'out' ? $ownerDraws->plus($amount) : $ownerDraws->minus($amount);
            } else {
                $cashDiff = $row->direction === 'in' ? $cashDiff->plus($amount) : $cashDiff->minus($amount);
            }
        }

        $netProfit = $grossProfit->minus($wastage)->plus($countDiff)->plus($manualDiff)->minus($expenses)->plus($cashDiff);

        $result = [
            'period' => $period->toArray(),
            'invoices_count' => (int) $sales->invoices,
            'gross_sales' => Money::str(Money::of($sales->subtotal)),
            'discounts' => Money::str(Money::of($sales->discounts)),
            'sales_total' => Money::str($salesTotal),
            'returns_total' => Money::str($returnsTotal),
            'net_sales' => Money::str($netSales),
            'cogs' => Money::str($cogs),
            'gross_profit' => Money::str($grossProfit),
            'gross_margin_percent' => $this->percent($grossProfit, $netSales),
            'wastage_cost' => Money::str($wastage),
            'stock_count_differences' => Money::str($countDiff),
            'stock_manual_adjustments' => Money::str($manualDiff),
            'expenses_total' => Money::str($expenses),
            'expenses_by_category' => $expensesByCategory->map(fn ($r) => [
                'category_id' => $r->category_id,
                'category_name_ar' => $r->name_ar,
                'count' => (int) $r->count,
                'total' => Money::str(Money::of($r->total)),
            ])->all(),
            'cash_differences' => Money::str($cashDiff),
            'net_profit' => Money::str($netProfit),
            'net_margin_percent' => $this->percent($netProfit, $netSales),
            'owner_draws' => Money::str($ownerDraws),
        ];

        if ($withBalances) {
            $result['balances'] = [
                'stock_value' => $this->balances->stockValue($branchId),
                'receivables' => $this->balances->customerDebtTotal($branchId),
                'payables' => $this->balances->supplierDebtTotal($branchId),
            ];
        }

        return $result;
    }

    private function percent(BigDecimal $part, BigDecimal $whole): ?string
    {
        return $whole->isZero() ? null : (string) $part->multipliedBy(100)->dividedBy($whole, 2, RoundingMode::HalfUp);
    }
}
