<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Purchase */
class PurchaseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'purchase_no' => $this->purchase_no,
            'supplier_invoice_no' => $this->supplier_invoice_no,
            'supplier' => $this->whenLoaded('supplier', fn () => ['id' => $this->supplier->id, 'name' => $this->supplier->name]),
            'purchased_at' => $this->purchased_at?->toIso8601ZuluString('millisecond'),
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'subtotal' => $this->subtotal,
            'discount_amount' => $this->discount_amount,
            'extra_costs' => $this->extra_costs,
            'total' => $this->total,
            'paid_amount' => $this->paid_amount,
            'balance_due' => $this->balance_due,
            'notes' => $this->notes,
            'void_reason' => $this->void_reason,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'product_unit_id' => $i->product_unit_id,
                'unit_code' => $i->unit_code,
                'quantity' => $i->quantity,
                'base_quantity' => $i->base_quantity,
                'unit_cost' => $i->unit_cost,
                'discount_amount' => $i->discount_amount,
                'line_total' => $i->line_total,
                'landed_unit_cost' => $i->landed_unit_cost,
                'expiry_date' => $i->expiry_date?->toDateString(),
            ])->values()),
        ];
    }
}
