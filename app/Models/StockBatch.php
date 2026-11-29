<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'uuid', 'branch_id', 'product_id', 'purchase_item_id', 'received_at', 'expiry_date',
    'initial_qty', 'remaining_qty', 'unit_cost', 'status',
])]
class StockBatch extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'expiry_date' => 'date',
            'initial_qty' => 'decimal:3',
            'remaining_qty' => 'decimal:3',
            'unit_cost' => 'decimal:4',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
