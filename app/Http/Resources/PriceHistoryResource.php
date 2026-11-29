<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\PriceHistory */
class PriceHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_unit_id' => $this->product_unit_id,
            'batch_id' => $this->batch_id,
            'price_type' => $this->price_type,
            'old_price' => $this->old_price,
            'new_price' => $this->new_price,
            'effective_from' => $this->effective_from?->toIso8601ZuluString('millisecond'),
            'effective_to' => $this->effective_to?->toIso8601ZuluString('millisecond'),
            'is_current' => $this->effective_to === null,
            'changed_by' => $this->whenLoaded('changedBy', fn () => [
                'id' => $this->changedBy->id,
                'name' => $this->changedBy->name,
            ]),
            'reason' => $this->reason,
        ];
    }
}
