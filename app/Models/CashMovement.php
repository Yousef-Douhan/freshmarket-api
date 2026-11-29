<?php

namespace App\Models;

use App\Enums\CashMovementType;
use App\Enums\PaymentDirection;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** حركة صندوق. لا تُعدَّل ولا تُحذف. */
#[Fillable([
    'uuid', 'branch_id', 'cash_account_id', 'cash_shift_id', 'direction', 'amount', 'movement_type',
    'source_type', 'source_id', 'moved_at', 'notes', 'device_id', 'created_by',
])]
class CashMovement extends BaseModel
{
    use HasUuid;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'direction' => PaymentDirection::class,
            'movement_type' => CashMovementType::class,
            'amount' => 'decimal:2',
            'moved_at' => 'datetime',
        ];
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }
}
