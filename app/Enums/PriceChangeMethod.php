<?php

namespace App\Enums;

enum PriceChangeMethod: string
{
    case Single = 'single';
    case BulkPercent = 'bulk_percent';
    case BulkAmount = 'bulk_amount';
    case BulkManual = 'bulk_manual';
    case FromPurchase = 'from_purchase';
}
