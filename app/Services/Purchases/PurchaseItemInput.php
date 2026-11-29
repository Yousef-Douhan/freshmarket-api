<?php

namespace App\Services\Purchases;

final readonly class PurchaseItemInput
{
    public function __construct(
        public int $productUnitId,
        public string $quantity,
        public string $unitCost,          // سعر وحدة الشراء (الصندوق مثلاً)
        public string $discountAmount = '0',
        public ?string $expiryDate = null, // Y-m-d
    ) {}
}
