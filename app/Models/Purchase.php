<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Models\Concerns\HasUuid;
use App\Models\Concerns\TracksPaymentState;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** فاتورة شراء. تُنشأ فقط من PurchaseService ولا تُعدَّل بنودها بعد التسجيل. */
#[Fillable([
    'uuid', 'branch_id', 'device_id', 'purchase_no', 'supplier_invoice_no', 'supplier_id', 'purchased_at',
    'status', 'payment_status', 'subtotal', 'discount_amount', 'extra_costs', 'total', 'paid_amount',
    'returned_amount', 'balance_due', 'attachment_path', 'notes', 'void_reason', 'voided_at', 'voided_by',
    'created_by',
])]
class Purchase extends BaseModel
{
    use HasUuid, TracksPaymentState;

    protected function casts(): array
    {
        return [
            'purchased_at' => 'datetime',
            'voided_at' => 'datetime',
            'payment_status' => PaymentStatus::class,
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'extra_costs' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'balance_due' => 'decimal:2',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_allocations')->withPivot('amount');
    }

    public function isVoided(): bool
    {
        return $this->status === 'voided';
    }
}
