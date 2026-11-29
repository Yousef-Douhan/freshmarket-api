<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/**
 * يولّد uuid تلقائياً عند الإنشاء إن لم يُرسل.
 * في المزامنة يرسل الجوال الـ uuid بنفسه (UUIDv7)، فلا يُستبدل.
 */
trait HasUuid
{
    public static function bootHasUuid(): void
    {
        static::creating(function ($model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid7();
            }
        });
    }

    public static function findByUuid(string $uuid): ?static
    {
        return static::query()->where('uuid', $uuid)->first();
    }
}
