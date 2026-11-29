<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\StockMovement */
class StockMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'moved_at' => $this->moved_at?->toIso8601ZuluString('millisecond'),
            'movement_type' => $this->movement_type,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'quantity' => $this->quantity,
            'qty_after' => $this->qty_after,
            'unit_cost' => $this->unit_cost,
            'total_cost' => $this->total_cost,
            'reason' => $this->reason,
            'batch_id' => $this->batch_id,
        ];
    }
}
