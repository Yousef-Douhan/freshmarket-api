<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'uuid', 'branch_id', 'device_id', 'count_no', 'status', 'scope', 'category_id', 'started_at',
    'started_by', 'approved_at', 'approved_by', 'difference_value', 'notes',
])]
class StockCount extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'approved_at' => 'datetime',
            'difference_value' => 'decimal:2',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }
}
