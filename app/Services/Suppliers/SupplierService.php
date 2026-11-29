<?php

namespace App\Services\Suppliers;

use App\Enums\LedgerSource;
use App\Models\Device;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Ledger\PartyLedgerService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class SupplierService
{
    public function __construct(private readonly PartyLedgerService $ledger) {}

    /**
     * مورد جديد، مع رصيد افتتاحي اختياري (مبلغ مستحق له من قبل) يُسجَّل قيداً دائناً.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data, ?Device $device = null): Supplier
    {
        return DB::transaction(function () use ($actor, $data, $device): Supplier {
            $supplier = Supplier::create([
                ...collect($data)->except('opening_balance')->all(),
                'branch_id' => $actor->branch_id,
            ]);

            $opening = Money::of($data['opening_balance'] ?? '0');
            if ($opening->isPositive()) {
                $this->ledger->postSupplier($supplier, LedgerSource::Opening, null, '0', $opening, 'رصيد افتتاحي', $actor, $device);
            }

            return $supplier->fresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Supplier $supplier, array $data): Supplier
    {
        $supplier->fill($data);

        if ($supplier->isDirty()) {
            $supplier->version++;
            $supplier->save();
        }

        return $supplier->fresh();
    }
}
