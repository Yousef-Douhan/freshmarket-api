<?php

namespace App\Models;

use App\Enums\WastageReason;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'uuid', 'branch_id', 'device_id', 'product_id', 'batch_id', 'stock_movement_id', 'quantity', 'reason',
    'unit_cost', 'total_cost', 'notes', 'photo_path', 'sale_return_id', 'recorded_at', 'recorded_by',
])]
class WastageRecord extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'reason' => WastageReason::class,
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'total_cost' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
