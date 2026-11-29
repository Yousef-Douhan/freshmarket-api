<?php

namespace App\Services\Auth;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * الدخول باسم المستخدم أو رقم الهاتف، وإصدار Token واحد لكل (مستخدم، جهاز).
 */
class LoginService
{
    public function __construct(private readonly DeviceRegistrar $devices) {}

    /**
     * @param  array{uuid: string, name: string, platform?: ?string, app_version?: ?string}  $deviceData
     * @return array{user: User, device: Device, token: string}
     *
     * @throws ValidationException
     */
    public function login(string $login, string $password, array $deviceData): array
    {
        $user = User::query()
            ->where('username', $login)
            ->orWhere('phone', $login)
            ->first();

        // نفس الرسالة لكل حالات الفشل حتى لا نكشف وجود اسم المستخدم من عدمه
        if ($user === null || ! Hash::check($password, $user->password) || ! $user->is_active) {
            throw ValidationException::withMessages([
                'login' => 'بيانات الدخول غير صحيحة أو الحساب غير مفعّل.',
            ]);
        }

        $device = $this->devices->register($user, $deviceData);

        $token = DB::transaction(function () use ($user, $device): string {
            $name = DeviceRegistrar::tokenName($device);

            // Token واحد فقط لكل مستخدم على نفس الجهاز
            $user->tokens()->where('name', $name)->delete();

            $user->forceFill(['last_login_at' => now()])->save();

            return $user->createToken($name)->plainTextToken;
        });

        return ['user' => $user, 'device' => $device, 'token' => $token];
    }
}
