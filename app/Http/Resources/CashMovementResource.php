<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\CashMovement */
class CashMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'cash_account_id' => $this->cash_account_id,
            'cash_shift_id' => $this->cash_shift_id,
            'direction' => $this->direction,
            'amount' => $this->amount,
            'movement_type' => $this->movement_type,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'notes' => $this->notes,
            'moved_at' => $this->moved_at?->toIso8601ZuluString('millisecond'),
            'created_by' => $this->created_by,
        ];
    }
}
