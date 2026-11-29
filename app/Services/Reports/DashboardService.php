<?php

namespace App\Services\Reports;

use App\Enums\CashMovementType;
use App\Models\CashShift;
use App\Models\Device;
use App\Models\User;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * لوحة التحكم (FR-18). الأقسام حسب الصلاحية:
 * - للجميع: مبيعاتي اليوم ووردية الجهاز المفتوحة.
 * - reports.financial: مؤشرات اليوم المالية، مقارنة بالأمس، رسم آخر 7 أيام، الأكثر مبيعاً، الأرصدة.
 * - reports.stock: تنبيهات المخزون.
 * كلها محسوبة من الجداول الأصلية مباشرة (لا تعتمد على ملخص مخزّن).
 */
class DashboardService
{
    public function __construct(
        private readonly ProfitLossService $profitLoss,
        private readonly SalesReportService $sales,
        private readonly BalancesReportService $balances,
        private readonly InventoryReportService $inventory,
    ) {}

    /** @return array<string, mixed> */
    public function build(User $user, ?Device $device): array
    {
        $branchId = $user->branch_id;
        $tz = $user->branch->timezone;
        $today = ReportPeriod::today($tz);

        $data = [
            'date' => $today->from->toDateString(),
            'timezone' => $tz,
            'my_sales_today' => $this->mySales($user, $today),
            'open_shift' => $this->openShift($device),
        ];

        if ($user->can('reports.financial')) {
            $data['today'] = $this->todayFinancials($branchId, $today);
            $data['last_7_days'] = array_map(fn (array $d) => [
                'date' => $d['date'],
                'invoices_count' => $d['invoices_count'],
                'net_sales' => $d['net_sales'],
                'gross_profit' => $d['gross_profit'],
            ], $this->sales->daily($branchId, ReportPeriod::lastDays(7, $tz))['days']);
            $data['top_products_today'] = $this->sales->byProduct($branchId, $today, 'revenue', 'desc', null, 5)['rows'];
            $data['balances'] = [
                'receivables' => $this->balances->customerDebtTotal($branchId),
                'payables' => $this->balances->supplierDebtTotal($branchId),
                'stock_value' => $this->balances->stockValue($branchId),
            ];
            $data['sales_needing_review'] = DB::table('sales')
                ->where('branch_id', $branchId)->where('status', 'completed')->where('review_required', true)->count();
        }

        if ($user->can('reports.stock')) {
            $data['stock_alerts'] = $this->inventory->stockValue($branchId)['totals'] + [
                'expiring_within_3_days' => DB::table('stock_batches')
                    ->where('branch_id', $branchId)->where('status', 'active')->where('remaining_qty', '>', 0)
                    ->whereNotNull('expiry_date')
                    ->where('expiry_date', '<=', CarbonImmutable::now($tz)->addDays(3)->toDateString())
                    ->count(),
            ];
            unset($data['stock_alerts']['stock_value']);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function todayFinancials(int $branchId, ReportPeriod $today): array
    {
        $pl = $this->profitLoss->compute($branchId, $today, withBalances: false);
        $yesterday = $this->profitLoss->compute($branchId, ReportPeriod::of(
            $today->from->subDay()->toDateString(), $today->from->subDay()->toDateString(), $today->timezone
        ), withBalances: false);

        $cash = DB::table('cash_movements')
            ->where('branch_id', $branchId)->where('direction', 'in')
            ->whereIn('movement_type', [CashMovementType::SalePayment->value, CashMovementType::CustomerPayment->value])
            ->where('moved_at', '>=', $today->startUtc())->where('moved_at', '<', $today->endUtc())
            ->groupBy('movement_type')
            ->selectRaw('movement_type, SUM(amount) AS total')
            ->pluck('total', 'movement_type');

        $atSale = Money::of($cash[CashMovementType::SalePayment->value] ?? null);
        $collectedDebt = Money::of($cash[CashMovementType::CustomerPayment->value] ?? null);
        $newDebt = Money::of($pl['sales_total'])->minus($atSale);

        return [
            'invoices_count' => $pl['invoices_count'],
            'sales_total' => $pl['sales_total'],
            'returns_total' => $pl['returns_total'],
            'net_sales' => $pl['net_sales'],
            'gross_profit' => $pl['gross_profit'],
            'expenses_total' => $pl['expenses_total'],
            'wastage_cost' => $pl['wastage_cost'],
            'net_profit' => $pl['net_profit'],
            'cash_collected' => Money::str($atSale->plus($collectedDebt)),
            'collected_debt' => Money::str($collectedDebt),
            'new_debt' => Money::str(BigDecimal::max($newDebt, BigDecimal::zero())),
            'average_invoice' => $pl['invoices_count'] === 0 ? '0.00'
                : (string) Money::of($pl['sales_total'])->dividedBy($pl['invoices_count'], 2, RoundingMode::HalfUp),
            'vs_yesterday' => [
                'net_sales' => $yesterday['net_sales'],
                'net_sales_change_percent' => $this->change(Money::of($pl['net_sales']), Money::of($yesterday['net_sales'])),
                'net_profit' => $yesterday['net_profit'],
            ],
        ];
    }

    /** @return array{invoices_count: int, total: string} */
    private function mySales(User $user, ReportPeriod $today): array
    {
        $row = DB::table('sales')
            ->where('cashier_id', $user->id)->where('status', 'completed')
            ->where('sold_at', '>=', $today->startUtc())->where('sold_at', '<', $today->endUtc())
            ->selectRaw('COUNT(*) AS invoices, SUM(total) AS total')
            ->first();

        return ['invoices_count' => (int) $row->invoices, 'total' => Money::str(Money::of($row->total))];
    }

    /** @return array<string, mixed>|null */
    private function openShift(?Device $device): ?array
    {
        if ($device === null) {
            return null;
        }
        $shift = CashShift::query()->where('device_id', $device->id)->where('status', 'open')->first();

        return $shift === null ? null : [
            'id' => $shift->id,
            'opened_at' => $shift->opened_at?->toIso8601ZuluString('millisecond'),
            'opening_amount' => $shift->opening_amount,
        ];
    }

    private function change(BigDecimal $now, BigDecimal $before): ?string
    {
        return $before->isZero() ? null : (string) $now->minus($before)->multipliedBy(100)->dividedBy($before, 2, RoundingMode::HalfUp);
    }
}
