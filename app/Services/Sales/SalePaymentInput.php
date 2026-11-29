<?php

namespace App\Services\Sales;

final readonly class SalePaymentInput
{
    public function __construct(
        public int $paymentMethodId,
        public string $amount,
        public ?string $uuid = null,
    ) {}
}
