<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['branch_id', 'code', 'name_ar', 'name_en', 'cash_account_id', 'is_active', 'sort_order'])]
class PaymentMethod extends BaseModel
{
    public const CASH = 'cash';
    public const BANK_TRANSFER = 'bank_transfer';
    public const WALLET = 'wallet';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }
}
