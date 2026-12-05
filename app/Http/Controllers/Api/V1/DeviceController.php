<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ManagedDeviceResource;
use App\Models\Device;
use App\Services\Auth\DeviceRegistrar;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * أجهزة الفرع. إيقاف جهاز (ضائع أو مسروق) يحذف جلساته فوراً ويمنع الدخول منه،
 * والإعادة تسمح بالدخول من جديد بنفس الكود حتى يستمر ترقيم فواتيره.
 */
class DeviceController extends Controller
{
    /** GET /api/v1/devices */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorizeManage($request);

        $devices = Device::query()
            ->where('branch_id', $request->user()->branch_id)
            ->with('user:id,name')
            ->orderByRaw('revoked_at IS NOT NULL')
            ->orderBy('code')
            ->get();

        return ManagedDeviceResource::collection($devices);
    }

    /** POST /api/v1/devices/{device}/revoke */
    public function revoke(Request $request, Device $device, DeviceRegistrar $registrar): ManagedDeviceResource
    {
        $this->authorizeManage($request);
        $this->ensureSameBranch($request, $device);

        if ($request->attributes->get('device')?->id === $device->id) {
            throw new BusinessRuleException('لا يمكنك إيقاف الجهاز الذي تستخدمه الآن.');
        }

        if (! $device->isRevoked()) {
            $registrar->revoke($device);
        }

        return ManagedDeviceResource::make($device->fresh()->load('user:id,name'));
    }

    /** POST /api/v1/devices/{device}/restore */
    public function restore(Request $request, Device $device): ManagedDeviceResource
    {
        $this->authorizeManage($request);
        $this->ensureSameBranch($request, $device);

        $device->forceFill(['revoked_at' => null])->save();

        return ManagedDeviceResource::make($device->fresh()->load('user:id,name'));
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->can('users.manage'), 403);
    }

    private function ensureSameBranch(Request $request, Device $device): void
    {
        abort_if($device->branch_id !== $request->user()->branch_id, 404);
    }
}
