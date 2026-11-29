<?php

namespace App\Services\Pricing;

use App\Enums\PriceType;

/**
 * سطر واحد في عملية تغيير الأسعار: وحدة منتج + نوع السعر + السعر الجديد.
 * السعر نص عشري ("7.50") وليس float، حتى لا يدخل خطأ تقريب.
 */
final readonly class PriceChangeItem
{
    public function __construct(
        public int $productUnitId,
        public PriceType $type,
        public string $newPrice,
    ) {}
}
