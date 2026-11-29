<?php

namespace App\Services\Auth;

use App\Exceptions\Auth\DeviceRevokedException;
use App\Models\Branch;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * يسجّل جهاز الجوال أول مرة أو يتعرّف عليه بالـ uuid الذي يولّده التطبيق عند التثبيت.
 * كل جهاز يأخذ كوداً ثابتاً في فرعه (A01..A99 ثم B01..) يدخل في ترقيم الفواتير،
 * لذلك لا يتكرر رقم فاتورة بين جهازين حتى لو عملا دون إنترنت.
 */
class DeviceRegistrar
{
    private const PER_LETTER = 99;

    /**
     * @param  array{uuid: string, name: string, platform?: ?string, app_version?: ?string}  $data
     *
     * @throws DeviceRevokedException
     */
    public function register(User $user, array $data): Device
    {
        return DB::transaction(function () use ($user, $data): Device {
            $device = Device::query()->where('uuid', $data['uuid'])->lockForUpdate()->first();

            if ($device !== null) {
                if ($device->isRevoked() || $device->branch_id !== $user->branch_id) {
                    throw new DeviceRevokedException;
                }

                $device->fill([
                    'user_id' => $user->id,
                    'name' => $data['name'],
                    'platform' => $data['platform'] ?? $device->platform,
                    'app_version' => $data['app_version'] ?? $device->app_version,
                ])->save();

                return $device;
            }

            // قفل صف الفرع يمنع جهازين جديدين من أخذ نفس الكود في نفس اللحظة
            Branch::query()->whereKey($user->branch_id)->lockForUpdate()->first();

            return Device::create([
                'uuid' => $data['uuid'],
                'branch_id' => $user->branch_id,
                'user_id' => $user->id,
                'code' => $this->nextCode($user->branch_id),
                'name' => $data['name'],
                'platform' => $data['platform'] ?? null,
                'app_version' => $data['app_version'] ?? null,
            ]);
        });
    }

    public function revoke(Device $device): void
    {
        DB::transaction(function () use ($device): void {
            $device->forceFill(['revoked_at' => now()])->save();

            // حذف كل Tokens هذا الجهاز: الطلب التالي منه يُرفض فوراً
            \Laravel\Sanctum\PersonalAccessToken::query()
                ->where('name', self::tokenName($device))
                ->delete();
        });
    }

    public static function tokenName(Device $device): string
    {
        return 'device:'.$device->uuid;
    }

    public static function uuidFromTokenName(?string $name): ?string
    {
        return ($name !== null && str_starts_with($name, 'device:')) ? substr($name, 7) : null;
    }

    private function nextCode(int $branchId): string
    {
        $index = Device::query()->where('branch_id', $branchId)->count();

        $letter = chr(ord('A') + intdiv($index, self::PER_LETTER));
        $number = ($index % self::PER_LETTER) + 1;

        return $letter.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
    }
}
