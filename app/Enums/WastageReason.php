<?php

namespace App\Enums;

enum WastageReason: string
{
    case Spoiled = 'spoiled';
    case Overripe = 'overripe';
    case Damaged = 'damaged';
    case Expired = 'expired';
    case ReturnedDamaged = 'returned_damaged';
    case Other = 'other';

    public function labelAr(): string
    {
        return match ($this) {
            self::Spoiled => 'تالف',
            self::Overripe => 'نضج زائد',
            self::Damaged => 'كسر أو ضرر',
            self::Expired => 'انتهاء صلاحية',
            self::ReturnedDamaged => 'مرتجع تالف',
            self::Other => 'أخرى',
        };
    }
}
