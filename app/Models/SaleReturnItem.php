<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'sale_return_id', 'sale_item_id', 'product_id', 'quantity', 'base_quantity',
    'unit_price', 'line_total', 'unit_cost', 'line_cost', 'condition',
])]
class SaleReturnItem extends BaseModel
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'base_quantity' => 'decimal:3',
            'unit_price' => 'decimal:4',
            'line_total' => 'decimal:2',
            'unit_cost' => 'decimal:4',
            'line_cost' => 'decimal:2',
        ];
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }
}
