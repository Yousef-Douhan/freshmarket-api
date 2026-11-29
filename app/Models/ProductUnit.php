<?php

namespace App\Models;

use App\Enums\PriceType;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * sale_price و purchase_price ليست ضمن Fillable عمداً:
 * لا تتغير إلا عبر PriceService التي تكتب السجل التاريخي في نفس الـ Transaction.
 */
#[Fillable([
    'uuid', 'product_id', 'unit_id', 'conversion_factor', 'barcode',
    'is_default_sale', 'is_default_purchase', 'is_active',
])]
class ProductUnit extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'conversion_factor' => 'decimal:6',
            'sale_price' => 'decimal:2',
            'purchase_price' => 'decimal:2',
            'price_updated_at' => 'datetime',
            'is_default_sale' => 'boolean',
            'is_default_purchase' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function priceHistory(): HasMany
    {
        return $this->hasMany(PriceHistory::class);
    }

    /** سطر سعر البيع الساري حالياً. */
    public function currentSalePrice(): HasOne
    {
        return $this->hasOne(PriceHistory::class)
            ->where('price_type', PriceType::Sale->value)
            ->whereNull('effective_to');
    }

    /** سطر سعر الشراء الساري حالياً. */
    public function currentPurchasePrice(): HasOne
    {
        return $this->hasOne(PriceHistory::class)
            ->where('price_type', PriceType::Purchase->value)
            ->whereNull('effective_to');
    }
}
