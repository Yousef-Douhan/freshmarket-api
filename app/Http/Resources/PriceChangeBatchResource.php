<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\PriceChangeBatch */
class PriceChangeBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'method' => $this->method,
            'method_value' => $this->method_value,
            'reason' => $this->reason,
            'items_count' => $this->items_count,
            'created_at' => $this->created_at?->toIso8601ZuluString('millisecond'),
            'items' => PriceHistoryResource::collection($this->whenLoaded('items')),
        ];
    }
}
