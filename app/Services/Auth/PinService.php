<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * رمز PIN: دخول سريع على الجهاز، وموافقة المدير على عمليات الكاشير
 * (سعر خاص، تجاوز سقف دين...). يُخزَّن مشفّراً مثل كلمة المرور.
 */
class PinService
{
    private const MAX_ATTEMPTS = 5;

    public function set(User $user, string $pin): void
    {
        $user->forceFill(['pin_hash' => Hash::make($pin)])->save();
    }

    /**
     * يتحقق من PIN مستخدم آخر يوافق على العملية، ويعيده إن كان صحيحاً.
     * 5 محاولات خاطئة لنفس المستخدم = قفل 5 دقائق، حتى لا يُخمَّن الرمز.
     *
     * @throws ValidationException
     */
    public function verifyApprover(int $userId, string $pin, int $branchId): User
    {
        $key = 'pin-approval:'.$userId;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'approval.pin' => 'محاولات كثيرة لرمز الموافقة. حاول بعد '.ceil(RateLimiter::availableIn($key) / 60).' دقائق.',
            ]);
        }

        $approver = User::query()->where('branch_id', $branchId)->where('is_active', true)->find($userId);

        if ($approver === null || $approver->pin_hash === null || ! Hash::check($pin, $approver->pin_hash)) {
            RateLimiter::hit($key, 300);

            throw ValidationException::withMessages(['approval.pin' => 'رمز الموافقة غير صحيح.']);
        }

        RateLimiter::clear($key);

        return $approver;
    }
}
