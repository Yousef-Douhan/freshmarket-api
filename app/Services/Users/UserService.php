<?php

namespace App\Services\Users;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Support\Facades\DB;

/**
 * إدارة المستخدمين من المدير: الإضافة، والتعديل، والإيقاف، وتغيير كلمة المرور.
 *
 * كل مستخدم له دور واحد (admin, cashier, inventory_manager). المستخدم لا يُحذف أبداً
 * لأن الفواتير والحركات تشير إليه: الإيقاف فقط، ويُلغي كل جلساته فوراً.
 */
class UserService
{
    public const ROLES = [Roles::ADMIN, Roles::CASHIER, Roles::INVENTORY_MANAGER];

    /** @param array{name: string, username: string, phone?: ?string, password: string, role: string, is_active?: bool} $data */
    public function create(User $actor, array $data): User
    {
        return DB::transaction(function () use ($actor, $data): User {
            $user = User::create([
                'branch_id' => $actor->branch_id,
                'name' => $data['name'],
                'username' => $data['username'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'locale' => 'ar',
                'is_active' => $data['is_active'] ?? true,
            ]);
            $user->syncRoles([$data['role']]);

            return $user;
        });
    }

    /** @param array{name?: string, username?: string, phone?: ?string, role?: string, is_active?: bool} $data */
    public function update(User $actor, User $user, array $data): User
    {
        return DB::transaction(function () use ($actor, $user, $data): User {
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $deactivating = array_key_exists('is_active', $data) && ! $data['is_active'] && $user->is_active;
            $demoting = isset($data['role']) && $data['role'] !== Roles::ADMIN && $user->hasRole(Roles::ADMIN);

            if ($user->is($actor) && ($deactivating || $demoting)) {
                throw new BusinessRuleException('لا يمكنك إيقاف حسابك أو تغيير دورك بنفسك.');
            }
            if (($deactivating || $demoting) && $user->hasRole(Roles::ADMIN) && $this->activeAdmins($user->branch_id) <= 1) {
                throw new BusinessRuleException('يجب أن يبقى مدير واحد فعّال على الأقل.');
            }

            $user->fill(array_intersect_key($data, array_flip(['name', 'username', 'phone', 'is_active'])))->save();

            if (isset($data['role'])) {
                $user->syncRoles([$data['role']]);
            }
            if ($deactivating) {
                $user->tokens()->delete(); // يخرج من كل الأجهزة فوراً
            }

            return $user->fresh();
        });
    }

    /** كلمة مرور جديدة يضعها المدير. تُلغى جلسات المستخدم على كل الأجهزة إلا الجلسة الحالية إن كان هو نفسه. */
    public function resetPassword(User $actor, User $user, string $password): void
    {
        DB::transaction(function () use ($actor, $user, $password): void {
            $user->forceFill(['password' => $password])->save();

            $tokens = $user->tokens();
            if ($user->is($actor) && $actor->currentAccessToken() !== null) {
                $tokens->whereKeyNot($actor->currentAccessToken()->getKey());
            }
            $tokens->delete();
        });
    }

    private function activeAdmins(int $branchId): int
    {
        return User::role(Roles::ADMIN)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->count();
    }
}
