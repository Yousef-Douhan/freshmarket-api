<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'purchase_id', 'product_id', 'product_unit_id', 'unit_code', 'quantity', 'conversion_factor',
    'base_quantity', 'unit_cost', 'discount_amount', 'line_total', 'discount_share', 'extra_cost_share',
    'landed_unit_cost', 'expiry_date', 'returned_quantity',
])]
class PurchaseItem extends BaseModel
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'conversion_factor' => 'decimal:6',
            'base_quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'discount_share' => 'decimal:2',
            'extra_cost_share' => 'decimal:2',
            'landed_unit_cost' => 'decimal:4',
            'expiry_date' => 'date',
            'returned_quantity' => 'decimal:3',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class);
    }
}
