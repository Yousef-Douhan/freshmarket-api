<?php

namespace App\Services\Purchases;

use App\Services\Sales\SalePaymentInput;
use Carbon\CarbonInterface;

final readonly class PurchaseInput
{
    /**
     * @param  list<PurchaseItemInput>  $items
     * @param  list<SalePaymentInput>  $payments  دفعات للمورد عند الاستلام
     */
    public function __construct(
        public int $supplierId,
        public array $items,
        public array $payments = [],
        public string $discountAmount = '0',
        public string $extraCosts = '0',          // نقل، تحميل...
        public ?string $supplierInvoiceNo = null,
        public ?CarbonInterface $purchasedAt = null,
        public bool $updatePurchasePrices = false, // تحديث سعر الشراء الحالي للمنتجات
        public ?string $notes = null,
        public ?string $uuid = null,
    ) {}
}
