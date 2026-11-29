<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'uuid', 'branch_id', 'category_id', 'name_ar', 'name_en', 'sku', 'image_path',
    'base_unit_id', 'min_stock_qty', 'default_supplier_id', 'track_batches',
    'shelf_life_days', 'is_active', 'created_by',
])]
class Product extends BaseModel
{
    use HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'min_stock_qty' => 'decimal:3',
            'track_batches' => 'boolean',
            'shelf_life_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function defaultSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'default_supplier_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** كل وحدات البيع (كغم، غرام، صندوق...) مع أسعارها. */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    /** وحدة البيع الافتراضية التي تظهر أولاً في شاشة POS. */
    public function defaultSaleUnit(): HasOne
    {
        return $this->hasOne(ProductUnit::class)->where('is_default_sale', true);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** بحث بالاسم العربي أو الإنجليزي أو SKU. */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        if (blank($term)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term): void {
            $q->where('name_ar', 'like', "%{$term}%")
                ->orWhere('name_en', 'like', "%{$term}%")
                ->orWhere('sku', $term);
        });
    }
}
