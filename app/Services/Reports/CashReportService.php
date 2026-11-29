<?php

namespace App\Services\Reports;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** تقرير حركة الصندوق (أرصدة افتتاحية وختامية لكل حساب + الورديات) وتقرير المصروفات. */
class CashReportService
{
    /** @return array<string, mixed> */
    public function cashFlow(int $branchId, ReportPeriod $period, ?int $accountId = null): array
    {
        $accounts = DB::table('cash_accounts')
            ->where('branch_id', $branchId)
            ->when($accountId !== null, fn ($q) => $q->where('id', $accountId))
            ->orderBy('id')
            ->get(['id', 'name_ar', 'type', 'balance']);

        $net = fn (string $op, string $at) => DB::table('cash_movements')
            ->where('branch_id', $branchId)
            ->where('moved_at', $op, $at)
            ->groupBy('cash_account_id')
            ->selectRaw("cash_account_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) AS net")
            ->pluck('net', 'cash_account_id');

        $after = $net('>=', $period->endUtc());

        $byType = DB::table('cash_movements')
            ->where('branch_id', $branchId)
            ->where('moved_at', '>=', $period->startUtc())->where('moved_at', '<', $period->endUtc())
            ->when($accountId !== null, fn ($q) => $q->where('cash_account_id', $accountId))
            ->groupBy('cash_account_id', 'movement_type', 'direction')
            ->selectRaw('cash_account_id, movement_type, direction, COUNT(*) AS movements, SUM(amount) AS total')
            ->orderBy('movement_type')
            ->get()
            ->groupBy('cash_account_id');

        $out = [];
        $grand = new Sums(['opening', 'in', 'out', 'closing']);
        foreach ($accounts as $a) {
            $in = BigDecimal::zero();
            $outTotal = BigDecimal::zero();
            $types = [];
            foreach ($byType->get($a->id, collect()) as $row) {
                $amount = Money::of($row->total);
                if ($row->direction === 'in') {
                    $in = $in->plus($amount);
                } else {
                    $outTotal = $outTotal->plus($amount);
                }
                $types[] = ['type' => $row->movement_type, 'direction' => $row->direction, 'movements' => (int) $row->movements, 'total' => Money::str($amount)];
            }

            $closing = Money::of($a->balance)->minus(Money::of($after[$a->id] ?? null));
            $opening = $closing->minus($in)->plus($outTotal);
            $grand->add('opening', $opening)->add('in', $in)->add('out', $outTotal)->add('closing', $closing);

            $out[] = [
                'cash_account_id' => $a->id,
                'name_ar' => $a->name_ar,
                'type' => $a->type,
                'opening_balance' => Money::str($opening),
                'total_in' => Money::str($in),
                'total_out' => Money::str($outTotal),
                'closing_balance' => Money::str($closing),
                'by_type' => $types,
            ];
        }

        $shifts = DB::table('cash_shifts')
            ->join('users', 'users.id', '=', 'cash_shifts.opened_by')
            ->where('cash_shifts.branch_id', $branchId)
            ->where('cash_shifts.opened_at', '>=', $period->startUtc())->where('cash_shifts.opened_at', '<', $period->endUtc())
            ->when($accountId !== null, fn ($q) => $q->where('cash_shifts.cash_account_id', $accountId))
            ->orderBy('cash_shifts.opened_at')
            ->get(['cash_shifts.id', 'cash_shifts.device_id', 'users.name AS opened_by', 'cash_shifts.opened_at', 'cash_shifts.closed_at',
                'cash_shifts.status', 'cash_shifts.opening_amount', 'cash_shifts.expected_amount', 'cash_shifts.counted_amount', 'cash_shifts.difference']);

        $diff = BigDecimal::zero();
        foreach ($shifts as $s) {
            $diff = $diff->plus(Money::of($s->difference));
        }

        return [
            'accounts' => $out,
            'totals' => $grand->toStrings(),
            'shifts' => $shifts->map(fn ($s) => [
                'id' => $s->id,
                'device_id' => $s->device_id,
                'opened_by' => $s->opened_by,
                'opened_at' => $this->iso($s->opened_at),
                'closed_at' => $this->iso($s->closed_at),
                'status' => $s->status,
                'opening_amount' => $s->opening_amount,
                'expected_amount' => $s->expected_amount,
                'counted_amount' => $s->counted_amount,
                'difference' => $s->difference,
            ])->all(),
            'shifts_total_difference' => Money::str($diff),
        ];
    }

    /** @return array<string, mixed> */
    public function expenses(int $branchId, ReportPeriod $period, ?int $categoryId = null): array
    {
        $base = DB::table('expenses')
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->where('expenses.branch_id', $branchId)
            ->where('expenses.status', 'posted')
            ->whereBetween('expenses.expense_date', [$period->from->toDateString(), $period->to->toDateString()])
            ->when($categoryId !== null, fn ($q) => $q->where('expenses.expense_category_id', $categoryId));

        $byCategory = (clone $base)
            ->groupBy('expenses.expense_category_id', 'expense_categories.name_ar')
            ->selectRaw('expenses.expense_category_id AS id, expense_categories.name_ar, COUNT(*) AS count, SUM(expenses.amount) AS total')
            ->orderByRaw('SUM(expenses.amount) DESC')
            ->get();

        $byDay = (clone $base)
            ->groupBy('expenses.expense_date')
            ->selectRaw('expenses.expense_date AS day, SUM(expenses.amount) AS total')
            ->pluck('total', 'day');

        $total = BigDecimal::zero();
        foreach ($byCategory as $c) {
            $total = $total->plus(Money::of($c->total));
        }

        $items = (clone $base)
            ->join('users', 'users.id', '=', 'expenses.created_by')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'expenses.payment_method_id')
            ->orderByDesc('expenses.expense_date')->orderByDesc('expenses.id')
            ->limit(500)
            ->get(['expenses.id', 'expenses.expense_date', 'expense_categories.name_ar AS category_name_ar', 'expenses.amount',
                'expenses.description', 'payment_methods.name_ar AS payment_method_name_ar', 'users.name AS created_by',
                'expenses.receipt_image_path']);

        return [
            'by_category' => $byCategory->map(fn ($c) => [
                'category_id' => $c->id,
                'category_name_ar' => $c->name_ar,
                'count' => (int) $c->count,
                'total' => Money::str(Money::of($c->total)),
            ])->all(),
            'by_day' => array_map(fn (string $d) => ['date' => $d, 'total' => Money::str(Money::of($byDay[$d] ?? null))], $period->days()),
            'items' => $items->map(fn ($e) => [
                'id' => $e->id,
                'expense_date' => $e->expense_date,
                'category_name_ar' => $e->category_name_ar,
                'amount' => $e->amount,
                'description' => $e->description,
                'payment_method_name_ar' => $e->payment_method_name_ar,
                'created_by' => $e->created_by,
                'has_receipt' => $e->receipt_image_path !== null,
            ])->all(),
            'totals' => ['count' => $byCategory->sum(fn ($c) => (int) $c->count), 'total' => Money::str($total)],
        ];
    }

    private function iso(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')->toIso8601ZuluString('millisecond');
    }
}
