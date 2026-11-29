<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Models\PartyLedgerEntry;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * كشف حساب العميل لفترة (القسم 5 في المتطلبات):
 * الرصيد السابق، الحركات داخل الفترة، المجاميع، والرصيد النهائي.
 * التواريخ بتوقيت الفرع؛ الفترة تشمل اليوم الأخير كاملاً.
 */
class CustomerStatementService
{
    /**
     * @return array{opening_balance: string, total_debit: string, total_credit: string, closing_balance: string, entries: Collection<int, PartyLedgerEntry>, from: CarbonImmutable, to: CarbonImmutable}
     */
    public function build(Customer $customer, string $from, string $to, string $timezone = 'Asia/Hebron'): array
    {
        $start = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();

        $opening = PartyLedgerEntry::query()
            ->where('customer_id', $customer->id)
            ->where('entry_date', '<', $start)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->value('balance_after') ?? '0.00';

        $entries = PartyLedgerEntry::query()
            ->where('customer_id', $customer->id)
            ->whereBetween('entry_date', [$start, $end])
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $debit = $entries->reduce(fn ($sum, $e) => $sum->plus(Money::of($e->debit)), Money::of('0'));
        $credit = $entries->reduce(fn ($sum, $e) => $sum->plus(Money::of($e->credit)), Money::of('0'));

        return [
            'from' => $start->setTimezone($timezone),
            'to' => $end->setTimezone($timezone),
            'opening_balance' => Money::str(Money::of($opening)),
            'total_debit' => Money::str($debit),
            'total_credit' => Money::str($credit),
            'closing_balance' => Money::str(Money::of($opening)->plus($debit)->minus($credit)),
            'entries' => $entries,
        ];
    }
}
