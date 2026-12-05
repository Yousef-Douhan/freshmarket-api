<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * الجهاز كما يراه المدير: آخر مستخدم، وآخر مزامنة، وهل هو موقوف.
 *
 * @mixin \App\Models\Device
 */
class ManagedDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $current = $request->attributes->get('device');

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'code' => $this->code,
            'name' => $this->name,
            'platform' => $this->platform,
            'app_version' => $this->app_version,
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'last_push_at' => $this->last_push_at?->toIso8601ZuluString('millisecond'),
            'last_pull_at' => $this->last_pull_at?->toIso8601ZuluString('millisecond'),
            'registered_at' => $this->created_at?->toIso8601ZuluString('millisecond'),
            'revoked_at' => $this->revoked_at?->toIso8601ZuluString('millisecond'),
            'is_current' => $current !== null && $current->id === $this->id,
        ];
    }
}
