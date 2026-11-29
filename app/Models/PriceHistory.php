<?php

namespace App\Models;

use App\Enums\PriceType;
use App\Models\Concerns\HasUuid;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * السجل التاريخي للأسعار. السطر لا يُعدَّل إلا مرة واحدة: إغلاقه بـ effective_to.
 * open_flag عمود محسوب في قاعدة البيانات، لا يُكتب من التطبيق.
 */
#[Fillable([
    'uuid', 'product_unit_id', 'batch_id', 'price_type', 'old_price', 'new_price',
    'effective_from', 'effective_to', 'changed_by', 'device_id', 'reason',
])]
class PriceHistory extends BaseModel
{
    use HasUuid;

    public const UPDATED_AT = null;

    protected $table = 'price_history';

    protected function casts(): array
    {
        return [
            'price_type' => PriceType::class,
            'old_price' => 'decimal:2',
            'new_price' => 'decimal:2',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PriceChangeBatch::class, 'batch_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('effective_to');
    }

    /** السعر الذي كان سارياً في لحظة معينة. */
    public function scopeEffectiveAt(Builder $query, PriceType $type, DateTimeInterface $moment): Builder
    {
        return $query->where('price_type', $type->value)
            ->where('effective_from', '<=', $moment)
            ->where(function (Builder $q) use ($moment): void {
                $q->whereNull('effective_to')->orWhere('effective_to', '>', $moment);
            });
    }
}
