<?php

namespace App\Services\Ledger;

use App\Models\Customer;
use App\Models\PartyLedgerEntry;
use App\Models\Supplier;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * كشف حساب لعميل أو مورد لفترة: الرصيد السابق، الحركات، المجاميع، الرصيد النهائي.
 * التواريخ بتوقيت الفرع، والفترة تشمل اليوم الأخير كاملاً.
 * العميل: الرصيد = سابق + مدين − دائن. المورد: سابق + دائن − مدين.
 */
class PartyStatementService
{
    /**
     * @return array{opening_balance: string, total_debit: string, total_credit: string, closing_balance: string, entries: Collection<int, PartyLedgerEntry>, from: CarbonImmutable, to: CarbonImmutable}
     */
    public function build(Customer|Supplier $party, string $from, string $to, string $timezone = 'Asia/Hebron'): array
    {
        $column = $party instanceof Customer ? 'customer_id' : 'supplier_id';
        $start = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();

        $opening = PartyLedgerEntry::query()
            ->where($column, $party->id)
            ->where('entry_date', '<', $start)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->value('balance_after') ?? '0.00';

        $entries = PartyLedgerEntry::query()
            ->where($column, $party->id)
            ->whereBetween('entry_date', [$start, $end])
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        $debit = $entries->reduce(fn ($sum, $e) => $sum->plus(Money::of($e->debit)), Money::of('0'));
        $credit = $entries->reduce(fn ($sum, $e) => $sum->plus(Money::of($e->credit)), Money::of('0'));
        $closing = $party instanceof Customer
            ? Money::of($opening)->plus($debit)->minus($credit)
            : Money::of($opening)->plus($credit)->minus($debit);

        return [
            'from' => $start->setTimezone($timezone),
            'to' => $end->setTimezone($timezone),
            'opening_balance' => Money::str(Money::of($opening)),
            'total_debit' => Money::str($debit),
            'total_credit' => Money::str($credit),
            'closing_balance' => Money::str($closing),
            'entries' => $entries,
        ];
    }
}
