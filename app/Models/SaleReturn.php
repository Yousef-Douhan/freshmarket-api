<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'uuid', 'branch_id', 'device_id', 'return_no', 'sale_id', 'customer_id', 'returned_at',
    'refund_method', 'cash_account_id', 'total', 'applied_to_due', 'refunded_amount', 'cost_total',
    'reason', 'created_by',
])]
class SaleReturn extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'returned_at' => 'datetime',
            'total' => 'decimal:2',
            'applied_to_due' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'cost_total' => 'decimal:2',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class);
    }
}
