<?php

namespace App\Services\Customers;

use App\Enums\LedgerSource;
use App\Models\Customer;
use App\Models\Device;
use App\Models\User;
use App\Services\Ledger\PartyLedgerService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class CustomerService
{
    public function __construct(private readonly PartyLedgerService $ledger) {}

    /**
     * عميل جديد، مع رصيد افتتاحي اختياري (ديون قديمة من الدفتر الورقي)
     * يُسجَّل قيداً في دفتر الذمم لا رقماً يُكتب مباشرة في الرصيد.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data, ?Device $device = null): Customer
    {
        return DB::transaction(function () use ($actor, $data, $device): Customer {
            $customer = Customer::create([
                ...collect($data)->except('opening_balance')->all(),
                'branch_id' => $actor->branch_id,
                'created_by' => $actor->id,
            ]);

            $opening = Money::of($data['opening_balance'] ?? '0');
            if ($opening->isPositive()) {
                $this->ledger->postCustomer(
                    $customer, LedgerSource::Opening, null, $opening, '0',
                    'رصيد افتتاحي', $actor, $device,
                );
            }

            return $customer->fresh();
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Customer $customer, array $data): Customer
    {
        $customer->fill($data);

        if ($customer->isDirty()) {
            $customer->version++;
            $customer->save();
        }

        return $customer->fresh();
    }
}
