<?php

namespace App\Models\Concerns;

use App\Enums\PaymentStatus;
use App\Support\Money;

/**
 * مشترك بين فواتير البيع والشراء: يعيد حساب المتبقي والحالة
 * من total و paid_amount و returned_amount (لا يحفظ).
 * الفاتورة بإجمالي صفر تُعتبر مدفوعة.
 */
trait TracksPaymentState
{
    public function refreshPaymentState(): void
    {
        $total = Money::of($this->total);
        $settled = Money::of($this->paid_amount)->plus(Money::of($this->returned_amount));
        $balance = $total->minus($settled);

        $this->balance_due = Money::str($balance);
        $this->payment_status = match (true) {
            $balance->isZero() => PaymentStatus::Paid,
            $settled->isPositive() => PaymentStatus::Partial,
            default => PaymentStatus::Unpaid,
        };
    }
}
