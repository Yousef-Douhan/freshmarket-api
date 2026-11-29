<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * balance و total_purchases و total_paid محسوبة من دفتر الذمم:
 * ليست ضمن Fillable ولا تُحدَّث إلا من PartyLedgerService.
 */
#[Fillable(['uuid', 'branch_id', 'name', 'phone', 'address', 'notes', 'credit_limit', 'is_active', 'created_by'])]
class Customer extends BaseModel
{
    use HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'credit_limit' => 'decimal:2',
            'balance' => 'decimal:2',
            'total_purchases' => 'decimal:2',
            'total_paid' => 'decimal:2',
            'is_walk_in' => 'boolean',
            'is_active' => 'boolean',
            'last_activity_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(PartyLedgerEntry::class);
    }

    public function scopeWalkIn(Builder $query): Builder
    {
        return $query->where('is_walk_in', true);
    }

    public function scopeWithDebt(Builder $query): Builder
    {
        return $query->where('balance', '>', 0);
    }
}
