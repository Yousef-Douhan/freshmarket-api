<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\Auth\DeviceRegistrar;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * يُطبَّق بعد auth:sanctum على كل طلبات التطبيق:
 * يرفض الطلب إذا كان المستخدم معطلاً أو الجهاز ملغى،
 * ويضع الجهاز في الطلب لتستخدمه الـ Services: $request->attributes->get('device').
 */
class EnsureActiveDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->is_active) {
            return $this->reject('الحساب غير مفعّل.', 'user_inactive');
        }

        $uuid = DeviceRegistrar::uuidFromTokenName($user->currentAccessToken()?->name);
        $device = $uuid !== null ? Device::query()->where('uuid', $uuid)->first() : null;

        if ($device === null || $device->isRevoked()) {
            return $this->reject('تم إلغاء هذا الجهاز. تواصل مع المدير.', 'device_revoked');
        }

        $request->attributes->set('device', $device);

        return $next($request);
    }

    private function reject(string $message, string $code): Response
    {
        return response()->json(['message' => $message, 'code' => $code], 401);
    }
}
