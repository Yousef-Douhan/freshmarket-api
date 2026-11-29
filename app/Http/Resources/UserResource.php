<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * الصلاحيات تُرسل كاملة: التطبيق يخفي الأزرار ويفحص الصلاحية محلياً حتى دون إنترنت،
 * والخادم يعيد الفحص على كل طلب.
 *
 * @mixin \App\Models\User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'phone' => $this->phone,
            'email' => $this->email,
            'locale' => $this->locale,
            'has_pin' => $this->pin_hash !== null,
            'roles' => $this->getRoleNames()->values(),
            'permissions' => $this->getAllPermissions()->pluck('name')->sort()->values(),
            'branch' => BranchResource::make($this->whenLoaded('branch')),
        ];
    }
}
