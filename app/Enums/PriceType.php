<?php

namespace App\Enums;

enum PriceType: string
{
    case Sale = 'sale';
    case Purchase = 'purchase';
}
