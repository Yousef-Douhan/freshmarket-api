<?php

namespace App\Services\Sales;

use App\Enums\DiscountType;
use Carbon\CarbonInterface;

/**
 * مدخلات فاتورة بيع. المبالغ والكميات نصوص عشرية.
 * الحقول uuid و invoiceNo و soldAt و createdOffline و listPrice يرسلها التطبيق
 * عند مزامنة فاتورة صدرت دون إنترنت.
 */
final readonly class SaleInput
{
    /**
     * @param  list<SaleItemInput>  $items
     * @param  list<SalePaymentInput>  $payments
     */
    public function __construct(
        public array $items,
        public array $payments = [],
        public ?int $customerId = null,
        public DiscountType $discountType = DiscountType::None,
        public string $discountValue = '0',
        public ?string $uuid = null,
        public ?string $invoiceNo = null,
        public ?CarbonInterface $soldAt = null,
        public bool $createdOffline = false,
        public ?int $approvedBy = null,
        public ?string $notes = null,
        public bool $approvalVerified = true,  // false = الجهاز تحقق من PIN محلياً ولا يمكن للخادم إعادة التحقق

    ) {}
}
