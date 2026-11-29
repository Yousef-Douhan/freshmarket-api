<?php

namespace App\Models;

use App\Enums\StockMovementType;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** حركة مخزون. لا تُعدَّل ولا تُحذف. */
#[Fillable([
    'uuid', 'branch_id', 'product_id', 'batch_id', 'movement_type', 'source_type', 'source_id',
    'quantity', 'unit_cost', 'total_cost', 'qty_after', 'avg_cost_after', 'moved_at', 'reason',
    'device_id', 'created_by',
])]
class StockMovement extends BaseModel
{
    use HasUuid;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'movement_type' => StockMovementType::class,
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'total_cost' => 'decimal:2',
            'qty_after' => 'decimal:3',
            'avg_cost_after' => 'decimal:4',
            'moved_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class);
    }
}
