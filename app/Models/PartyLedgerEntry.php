<?php

namespace App\Models;

use App\Enums\LedgerSource;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** قيد في دفتر الذمم. لا يُعدَّل ولا يُحذف. */
#[Fillable([
    'uuid', 'branch_id', 'customer_id', 'supplier_id', 'entry_date', 'source_type', 'source_id',
    'debit', 'credit', 'balance_after', 'description', 'device_id', 'created_by',
])]
class PartyLedgerEntry extends BaseModel
{
    use HasUuid;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'entry_date' => 'datetime',
            'source_type' => LedgerSource::class,
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'balance_after' => 'decimal:2',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
