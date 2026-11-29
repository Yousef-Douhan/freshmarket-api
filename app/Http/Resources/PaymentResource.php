<?php

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'receipt_no' => $this->receipt_no,
            'direction' => $this->direction,
            'customer_id' => $this->customer_id,
            'payment_method_id' => $this->payment_method_id,
            'payment_method' => $this->whenLoaded('method', fn () => $this->method->name_ar),
            'amount' => $this->amount,
            'allocated_amount' => $this->allocated_amount,
            'unallocated_amount' => Money::str(Money::of($this->amount)->minus(Money::of($this->allocated_amount))),
            'paid_at' => $this->paid_at?->toIso8601ZuluString('millisecond'),
            'reference' => $this->reference,
            'status' => $this->status,
            'notes' => $this->notes,
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn ($a) => [
                'sale_id' => $a->sale_id,
                'amount' => $a->amount,
            ])->values()),
            'customer_balance_after' => $this->whenLoaded('customer', fn () => $this->customer->balance),
        ];
    }
}
