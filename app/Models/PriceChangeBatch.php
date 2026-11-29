<?php

namespace App\Models;

use App\Enums\PriceChangeMethod;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** سجل غير قابل للتعديل: created_at فقط. */
#[Fillable(['uuid', 'branch_id', 'user_id', 'device_id', 'method', 'method_value', 'reason', 'items_count'])]
class PriceChangeBatch extends BaseModel
{
    use HasUuid;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'method' => PriceChangeMethod::class,
            'method_value' => 'decimal:4',
            'items_count' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceHistory::class, 'batch_id');
    }
}
