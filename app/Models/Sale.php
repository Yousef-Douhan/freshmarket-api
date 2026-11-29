<?php

namespace App\Models;

use App\Enums\DiscountType;
use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Models\Concerns\HasUuid;
use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * فاتورة البيع. تُنشأ فقط من SaleService، ولا يتغير total أو بنودها بعد الإصدار.
 */
#[Fillable([
    'uuid', 'branch_id', 'device_id', 'invoice_no', 'customer_id', 'customer_name_snapshot',
    'customer_phone_snapshot', 'cashier_id', 'cash_shift_id', 'sold_at', 'status', 'payment_status',
    'subtotal', 'discount_type', 'discount_value', 'discount_amount', 'tax_amount', 'rounding_amount',
    'total', 'paid_amount', 'returned_amount', 'balance_due', 'cost_total', 'notes',
    'review_required', 'review_reasons', 'created_offline', 'synced_at',
    'void_reason', 'voided_at', 'voided_by',
])]
class Sale extends BaseModel
{
    use HasUuid;

    protected function casts(): array
    {
        return [
            'sold_at' => 'datetime',
            'voided_at' => 'datetime',
            'synced_at' => 'datetime',
            'status' => SaleStatus::class,
            'payment_status' => PaymentStatus::class,
            'discount_type' => DiscountType::class,
            'subtotal' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'rounding_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'balance_due' => 'decimal:2',
            'cost_total' => 'decimal:2',
            'review_required' => 'boolean',
            'review_reasons' => 'array',
            'created_offline' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_allocations')->withPivot('amount');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function isVoided(): bool
    {
        return $this->status === SaleStatus::Voided;
    }

    /**
     * يعيد حساب الرصيد المتبقي والحالة من paid_amount و returned_amount (لا يحفظ).
     * الفاتورة بإجمالي صفر تُعتبر مدفوعة.
     */
    public function refreshPaymentState(): void
    {
        $total = Money::of($this->total);
        $settled = Money::of($this->paid_amount)->plus(Money::of($this->returned_amount));
        $balance = $total->minus($settled);

        $this->balance_due = Money::str($balance);
        $this->payment_status = match (true) {
            $balance->isZero() => PaymentStatus::Paid,
            $settled->isPositive() => PaymentStatus::Partial,
            default => PaymentStatus::Unpaid,
        };
    }
}
