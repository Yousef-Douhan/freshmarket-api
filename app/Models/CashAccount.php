<?php

namespace App\Models;

use App\Enums\CashAccountType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** balance محسوب من cash_movements ولا يُحدَّث إلا من CashLedgerService. */
#[Fillable(['branch_id', 'name_ar', 'name_en', 'type', 'is_active'])]
class CashAccount extends BaseModel
{
    protected function casts(): array
    {
        return [
            'type' => CashAccountType::class,
            'balance' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }
}
