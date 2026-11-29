<?php

namespace App\Services\Sync;

use RuntimeException;

/** العملية تشير إلى مستند لم يصل للخادم بعد ← deferred، ويعيد الجهاز إرسالها لاحقاً. */
final class MissingDependency extends RuntimeException
{
    public function __construct(public readonly string $reference, public readonly string $uuid)
    {
        parent::__construct("المستند المشار إليه بـ {$reference} = {$uuid} لم يصل للخادم بعد.");
    }
}
