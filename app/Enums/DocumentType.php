<?php

namespace App\Enums;

enum DocumentType: string
{
    case Sale = 'sale';
    case SaleReturn = 'sale_return';
    case Purchase = 'purchase';
    case PurchaseReturn = 'purchase_return';
    case Payment = 'payment';
    case StockCount = 'stock_count';

    /** الحرف الذي يسبق رقم المستند: فاتورة بلا حرف، دفعة R، مرتجع RT... */
    public function prefix(): string
    {
        return match ($this) {
            self::Sale => '',
            self::SaleReturn => 'RT-',
            self::Purchase => 'PU-',
            self::PurchaseReturn => 'PR-',
            self::Payment => 'R-',
            self::StockCount => 'SC-',
        };
    }
}
