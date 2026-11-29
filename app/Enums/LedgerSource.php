<?php

namespace App\Enums;

enum LedgerSource: string
{
    case Opening = 'opening';
    case Sale = 'sale';
    case SaleVoid = 'sale_void';
    case SaleReturn = 'sale_return';
    case Payment = 'payment';
    case PaymentReversal = 'payment_reversal';
    case Purchase = 'purchase';
    case PurchaseVoid = 'purchase_void';
    case PurchaseReturn = 'purchase_return';
    case Adjustment = 'adjustment';
}
