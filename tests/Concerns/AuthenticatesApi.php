<?php

namespace Tests\Concerns;

use App\Models\Device;
use App\Models\User;
use App\Services\Auth\DeviceRegistrar;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CashSetupSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\ExpenseCategorySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Support\Str;

/**
 * مساعد للاختبارات: يُنشئ مستخدماً بدور معين وجهازاً مسجلاً، ويضع Token الجهاز في الطلبات.
 */
trait AuthenticatesApi
{
    protected function seedBasics(): void
    {
        $this->seed([BranchSeeder::class, UnitSeeder::class, CategorySeeder::class, CashSetupSeeder::class, ExpenseCategorySeeder::class, RolesAndPermissionsSeeder::class]);
    }

    protected function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function actingAsDevice(User $user): static
    {
        $device = app(DeviceRegistrar::class)->register($user, [
            'uuid' => (string) Str::uuid(),
            'name' => 'Test device',
        ]);

        $token = $user->createToken(DeviceRegistrar::tokenName($device))->plainTextToken;

        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    protected function actingAsRole(string $role): User
    {
        $user = $this->userWithRole($role);
        $this->actingAsDevice($user);

        return $user;
    }
}
