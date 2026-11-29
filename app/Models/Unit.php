<?php

namespace App\Models;

use App\Enums\UnitMeasure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name_ar', 'name_en', 'measure', 'allows_fraction'])]
class Unit extends BaseModel
{
    public const KG = 'KG';
    public const G = 'G';
    public const PIECE = 'PC';
    public const BOX = 'BOX';
    public const BUNDLE = 'BUNDLE';

    protected function casts(): array
    {
        return [
            'measure' => UnitMeasure::class,
            'allows_fraction' => 'boolean',
        ];
    }

    public function productUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }
}
