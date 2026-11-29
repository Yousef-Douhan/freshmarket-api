<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Sale */
class SaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canSeeCost = $request->user()?->can('reports.financial') ?? false;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'invoice_no' => $this->invoice_no,
            'sold_at' => $this->sold_at?->toIso8601ZuluString('millisecond'),
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'customer' => [
                'id' => $this->customer_id,
                'name' => $this->customer_name_snapshot,
                'phone' => $this->customer_phone_snapshot,
                'is_walk_in' => $this->customer_name_snapshot === null,
            ],
            'cashier' => $this->whenLoaded('cashier', fn () => ['id' => $this->cashier->id, 'name' => $this->cashier->name]),
            'subtotal' => $this->subtotal,
            'discount_type' => $this->discount_type,
            'discount_value' => $this->discount_value,
            'discount_amount' => $this->discount_amount,
            'tax_amount' => $this->tax_amount,
            'total' => $this->total,
            'paid_amount' => $this->paid_amount,
            'returned_amount' => $this->returned_amount,
            'balance_due' => $this->balance_due,
            'cost_total' => $this->when($canSeeCost, $this->cost_total),
            'notes' => $this->notes,
            'void_reason' => $this->void_reason,
            'review_required' => $this->review_required,
            'review_reasons' => $this->when($canSeeCost, $this->review_reasons),
            'created_offline' => $this->created_offline,
            'items' => SaleItemResource::collection($this->whenLoaded('items')),
            'returns' => $this->whenLoaded('returns', fn () => $this->returns->map(fn ($r) => [
                'id' => $r->id,
                'return_no' => $r->return_no,
                'returned_at' => $r->returned_at?->toIso8601ZuluString('millisecond'),
                'total' => $r->total,
                'refunded_amount' => $r->refunded_amount,
            ])->values()),
            'voided_at' => $this->voided_at?->toIso8601ZuluString('millisecond'),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($p) => [
                'receipt_no' => $p->receipt_no,
                'paid_at' => $p->paid_at?->toIso8601ZuluString('millisecond'),
                'allocated' => $p->pivot->amount,
            ])->values()),
        ];
    }
}
