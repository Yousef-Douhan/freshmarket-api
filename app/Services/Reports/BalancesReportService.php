<?php

namespace App\Services\Reports;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * تقارير الأرصدة اللحظية: ديون العملاء، ديون الموردين، وقيمة المخزون.
 * رصيد العميل الموجب = عليه لنا. رصيد المورد الموجب = علينا له.
 */
class BalancesReportService
{
    /**
     * @param  int|null  $inactiveDays  فقط من لم يتعامل منذ هذا العدد من الأيام (ديون متأخرة)
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function customerDebts(int $branchId, ?int $inactiveDays = null): array
    {
        $rows = DB::table('customers')
            ->where('branch_id', $branchId)->whereNull('deleted_at')
            ->where('balance', '>', 0)
            ->when($inactiveDays !== null, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('last_activity_at')
                ->orWhere('last_activity_at', '<', CarbonImmutable::now()->subDays($inactiveDays)->format('Y-m-d H:i:s.v'))))
            ->orderByDesc('balance')
            ->get(['id', 'name', 'phone', 'balance', 'credit_limit', 'total_purchases', 'total_paid', 'last_activity_at']);

        $total = BigDecimal::zero();
        $overLimit = 0;
        $out = [];
        foreach ($rows as $r) {
            $balance = Money::of($r->balance);
            $total = $total->plus($balance);
            $isOver = $r->credit_limit !== null && $balance->isGreaterThan(Money::of($r->credit_limit));
            $overLimit += $isOver ? 1 : 0;

            $out[] = [
                'customer_id' => $r->id,
                'name' => $r->name,
                'phone' => $r->phone,
                'balance' => Money::str($balance),
                'credit_limit' => $r->credit_limit,
                'over_limit' => $isOver,
                'total_purchases' => $r->total_purchases,
                'total_paid' => $r->total_paid,
                'last_activity_at' => $this->iso($r->last_activity_at),
                'days_since_activity' => $this->daysSince($r->last_activity_at),
            ];
        }

        return ['rows' => $out, 'totals' => ['customers_count' => count($out), 'over_limit_count' => $overLimit, 'total_debt' => Money::str($total)]];
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>} */
    public function supplierDebts(int $branchId): array
    {
        $rows = DB::table('suppliers')
            ->where('branch_id', $branchId)->whereNull('deleted_at')
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->get(['id', 'name', 'phone', 'balance', 'total_purchases', 'total_paid', 'last_activity_at']);

        $total = BigDecimal::zero();
        $out = [];
        foreach ($rows as $r) {
            $total = $total->plus(Money::of($r->balance));
            $out[] = [
                'supplier_id' => $r->id,
                'name' => $r->name,
                'phone' => $r->phone,
                'balance' => $r->balance,
                'total_purchases' => $r->total_purchases,
                'total_paid' => $r->total_paid,
                'last_activity_at' => $this->iso($r->last_activity_at),
                'days_since_activity' => $this->daysSince($r->last_activity_at),
            ];
        }

        return ['rows' => $out, 'totals' => ['suppliers_count' => count($out), 'total_debt' => Money::str($total)]];
    }

    public function customerDebtTotal(int $branchId): string
    {
        return Money::str(Money::of(DB::table('customers')->where('branch_id', $branchId)->whereNull('deleted_at')->where('balance', '>', 0)->sum('balance')));
    }

    public function supplierDebtTotal(int $branchId): string
    {
        return Money::str(Money::of(DB::table('suppliers')->where('branch_id', $branchId)->whereNull('deleted_at')->where('balance', '>', 0)->sum('balance')));
    }

    /** قيمة المخزون الحالي = Σ الكمية × متوسط التكلفة للأرصدة الموجبة. */
    public function stockValue(int $branchId): string
    {
        return Money::str(Money::of(DB::table('stock_levels')->where('branch_id', $branchId)->where('quantity', '>', 0)->sum('stock_value')));
    }

    private function iso(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')->toIso8601ZuluString('millisecond');
    }

    private function daysSince(?string $utc): ?int
    {
        return $utc === null ? null : (int) CarbonImmutable::parse($utc, 'UTC')->diffInDays(CarbonImmutable::now(), true);
    }
}
