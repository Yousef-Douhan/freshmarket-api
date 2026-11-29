<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\StockCount */
class StockCountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'count_no' => $this->count_no,
            'status' => $this->status,
            'scope' => $this->scope,
            'category_id' => $this->category_id,
            'started_at' => $this->started_at?->toIso8601ZuluString('millisecond'),
            'approved_at' => $this->approved_at?->toIso8601ZuluString('millisecond'),
            'difference_value' => $this->difference_value,
            'notes' => $this->notes,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'product_name_ar' => $i->relationLoaded('product') ? $i->product->name_ar : null,
                'expected_qty' => $i->expected_qty,
                'counted_qty' => $i->counted_qty,
                'difference' => $i->difference,
                'difference_value' => $i->difference_value,
            ])->values()),
        ];
    }
}
