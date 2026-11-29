<?php

namespace App\Services\Sales;

final readonly class SaleItemInput
{
    public function __construct(
        public int $productUnitId,
        public string $quantity,
        public ?string $unitPrice = null,     // null = السعر الرسمي
        public ?string $overrideReason = null,
        public string $discountAmount = '0',
        public ?string $listPrice = null,     // السعر الرسمي كما رآه الجهاز (للفواتير دون إنترنت)
        public ?string $uuid = null,
    ) {}
}
