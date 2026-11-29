<?php

namespace App\Models;

use App\Enums\PaymentDirection;
use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** دفعة. لا تُعدَّل: الخطأ يُصحَّح بدفعة عكسية. */
#[Fillable([
    'uuid', 'branch_id', 'device_id', 'receipt_no', 'direction', 'customer_id', 'supplier_id',
    'payment_method_id', 'cash_account_id', 'cash_shift_id', 'amount', 'allocated_amount', 'paid_at',
    'reference', 'status', 'reversal_of_payment_id', 'received_by', 'notes',
])]
class Payment extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'direction' => PaymentDirection::class,
            'amount' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
