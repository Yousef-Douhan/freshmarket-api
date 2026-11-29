<?php

namespace App\Exceptions;

use RuntimeException;

/** كل الأسعار المرسلة تساوي الأسعار الحالية: لا شيء يُحفظ. */
class NoPriceChangesException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('لم يتغير أي سعر.');
    }
}
