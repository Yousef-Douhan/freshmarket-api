<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\WastageRecord */
class WastageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'product_id' => $this->product_id,
            'product_name_ar' => $this->whenLoaded('product', fn () => $this->product->name_ar),
            'quantity' => $this->quantity,
            'reason' => $this->reason,
            'reason_ar' => $this->reason?->labelAr(),
            'unit_cost' => $this->unit_cost,
            'total_cost' => $this->total_cost,
            'notes' => $this->notes,
            'batch_id' => $this->batch_id,
            'recorded_at' => $this->recorded_at?->toIso8601ZuluString('millisecond'),
            'recorded_by' => $this->whenLoaded('recordedBy', fn () => $this->recordedBy->name),
        ];
    }
}
