<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Customer */
class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'phone' => $this->phone,
            'address' => $this->address,
            'notes' => $this->notes,
            'credit_limit' => $this->credit_limit,
            'balance' => $this->balance,
            'total_purchases' => $this->total_purchases,
            'total_paid' => $this->total_paid,
            'last_activity_at' => $this->last_activity_at?->toIso8601ZuluString('millisecond'),
            'is_walk_in' => $this->is_walk_in,
            'is_active' => $this->is_active,
            'version' => $this->version,
            'updated_at' => $this->updated_at?->toIso8601ZuluString('millisecond'),
        ];
    }
}
