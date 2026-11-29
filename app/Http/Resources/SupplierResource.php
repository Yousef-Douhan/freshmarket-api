<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Supplier */
class SupplierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'name' => $this->name,
            'phone' => $this->phone,
            'whatsapp' => $this->whatsapp,
            'contact_person' => $this->contact_person,
            'address' => $this->address,
            'notes' => $this->notes,
            'balance' => $this->balance, // موجب = مستحق للمورد
            'total_purchases' => $this->total_purchases,
            'total_paid' => $this->total_paid,
            'last_activity_at' => $this->last_activity_at?->toIso8601ZuluString('millisecond'),
            'is_active' => $this->is_active,
            'version' => $this->version,
        ];
    }
}
