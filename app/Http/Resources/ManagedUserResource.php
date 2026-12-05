<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * المستخدم كما يراه المدير في صفحة المستخدمين.
 *
 * @mixin \App\Models\User
 */
class ManagedUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'phone' => $this->phone,
            'role' => $this->getRoleNames()->first(),
            'is_active' => $this->is_active,
            'has_pin' => $this->pin_hash !== null,
            'last_login_at' => $this->last_login_at?->toIso8601ZuluString('millisecond'),
            'devices_count' => $this->whenCounted('devices'),
            'is_me' => $request->user()?->is($this->resource) ?? false,
        ];
    }
}
