<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * balance و total_purchases و total_paid أعمدة محسوبة من دفتر الذمم،
 * لذلك ليست ضمن Fillable: تُحدَّث فقط من PartyLedgerService.
 */
#[Fillable(['uuid', 'branch_id', 'name', 'phone', 'whatsapp', 'contact_person', 'address', 'notes', 'is_active'])]
class Supplier extends BaseModel
{
    use HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'total_purchases' => 'decimal:2',
            'total_paid' => 'decimal:2',
            'last_activity_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(PartyLedgerEntry::class);
    }

    public function defaultForProducts(): HasMany
    {
        return $this->hasMany(Product::class, 'default_supplier_id');
    }
}
