<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Services\Ledger\PartyStatementService;

/** واجهة مختصرة لكشف حساب العميل؛ المنطق في PartyStatementService. */
class CustomerStatementService
{
    public function __construct(private readonly PartyStatementService $statements) {}

    public function build(Customer $customer, string $from, string $to, string $timezone = 'Asia/Hebron'): array
    {
        return $this->statements->build($customer, $from, $to, $timezone);
    }
}
