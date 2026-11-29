<?php

namespace App\Models;

use App\Enums\CategoryKind;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['uuid', 'branch_id', 'name_ar', 'name_en', 'kind', 'color', 'icon', 'sort_order', 'is_active'])]
class Category extends BaseModel
{
    use HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'kind' => CategoryKind::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
