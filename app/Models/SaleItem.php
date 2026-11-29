<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** بند فاتورة مع لقطة السعر والتكلفة لحظة البيع. */
#[Fillable([
    'uuid', 'sale_id', 'product_id', 'product_unit_id', 'product_name_ar', 'product_name_en',
    'unit_code', 'conversion_factor', 'list_price', 'price_history_id', 'quantity', 'base_quantity',
    'unit_price', 'price_overridden', 'override_reason', 'override_approved_by', 'discount_amount',
    'invoice_discount_share', 'line_total', 'unit_cost', 'line_cost', 'returned_quantity',
])]
class SaleItem extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'conversion_factor' => 'decimal:6',
            'list_price' => 'decimal:2',
            'quantity' => 'decimal:3',
            'base_quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'price_overridden' => 'boolean',
            'discount_amount' => 'decimal:2',
            'invoice_discount_share' => 'decimal:2',
            'line_total' => 'decimal:2',
            'unit_cost' => 'decimal:4',
            'line_cost' => 'decimal:2',
            'returned_quantity' => 'decimal:3',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }
}
