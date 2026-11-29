<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\SaleReturn */
class SaleReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canSeeCost = $request->user()?->can('reports.financial') ?? false;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'return_no' => $this->return_no,
            'sale_id' => $this->sale_id,
            'returned_at' => $this->returned_at?->toIso8601ZuluString('millisecond'),
            'refund_method' => $this->refund_method,
            'total' => $this->total,
            'applied_to_due' => $this->applied_to_due,
            'refunded_amount' => $this->refunded_amount,
            'cost_total' => $this->when($canSeeCost, $this->cost_total),
            'reason' => $this->reason,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'sale_item_id' => $i->sale_item_id,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
                'condition' => $i->condition,
            ])->values()),
            'sale' => SaleResource::make($this->whenLoaded('sale')),
        ];
    }
}
