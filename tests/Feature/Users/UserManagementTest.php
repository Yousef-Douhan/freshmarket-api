<?php

namespace Tests\Feature\Users;

use App\Models\Device;
use App\Models\User;
use App\Services\Auth\DeviceRegistrar;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use AuthenticatesApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
    }

    #[Test]
    public function only_users_with_users_manage_can_see_users_and_devices(): void
    {
        $this->actingAsRole(Roles::CASHIER);

        $this->getJson('/api/v1/users')->assertForbidden();
        $this->getJson('/api/v1/devices')->assertForbidden();
        $this->postJson('/api/v1/users', [])->assertForbidden();
    }

    #[Test]
    public function an_admin_adds_a_cashier_who_can_log_in(): void
    {
        $this->actingAsRole(Roles::ADMIN);

        $this->postJson('/api/v1/users', [
            'name' => 'أحمد', 'username' => 'ahmad', 'phone' => '0599123456',
            'password' => 'cashier-pass', 'password_confirmation' => 'cashier-pass', 'role' => Roles::CASHIER,
        ])->assertCreated()
            ->assertJsonPath('data.username', 'ahmad')
            ->assertJsonPath('data.role', 'cashier')
            ->assertJsonPath('data.is_active', true);

        $this->postJson('/api/v1/users', [
            'name' => 'مكرر', 'username' => 'ahmad', 'password' => 'x', 'password_confirmation' => 'y', 'role' => 'boss',
        ])->assertUnprocessable()->assertJsonValidationErrors(['username', 'password', 'role']);

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->postJson('/api/v1/auth/login', [
            'login' => 'ahmad', 'password' => 'cashier-pass',
            'device' => ['uuid' => (string) Str::uuid(), 'name' => 'Phone', 'platform' => 'web'],
        ])->assertOk()->assertJsonPath('data.user.roles', ['cashier']);
    }

    #[Test]
    public function deactivating_a_user_logs_them_out_everywhere(): void
    {
        $admin = $this->userWithRole(Roles::ADMIN);
        $cashier = $this->userWithRole(Roles::CASHIER);
        $this->actingAsDevice($cashier);
        $this->assertSame(1, $cashier->tokens()->count());

        $this->actingAsDevice($admin);
        $this->patchJson("/api/v1/users/{$cashier->id}", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertSame(0, $cashier->tokens()->count());
    }

    #[Test]
    public function the_last_active_admin_cannot_be_deactivated_or_demoted(): void
    {
        $admin = $this->actingAsRole(Roles::ADMIN);

        $this->patchJson("/api/v1/users/{$admin->id}", ['is_active' => false])
            ->assertUnprocessable()->assertJsonPath('code', 'business_rule');
        $this->patchJson("/api/v1/users/{$admin->id}", ['role' => Roles::CASHIER])
            ->assertUnprocessable();

        $other = $this->userWithRole(Roles::ADMIN);
        $this->patchJson("/api/v1/users/{$other->id}", ['role' => Roles::CASHIER])
            ->assertOk()->assertJsonPath('data.role', 'cashier');
    }

    #[Test]
    public function an_admin_resets_a_password_and_old_sessions_end(): void
    {
        $admin = $this->userWithRole(Roles::ADMIN);
        $cashier = $this->userWithRole(Roles::CASHIER);
        $this->actingAsDevice($cashier);

        $this->actingAsDevice($admin);
        $this->putJson("/api/v1/users/{$cashier->id}/password", ['password' => 'new-pass-123', 'password_confirmation' => 'new-pass-123'])
            ->assertOk();

        $this->assertSame(0, $cashier->tokens()->count());
        $this->assertTrue(password_verify('new-pass-123', $cashier->fresh()->password));
    }

    #[Test]
    public function roles_list_their_permissions_in_arabic(): void
    {
        $this->actingAsRole(Roles::ADMIN);

        $response = $this->getJson('/api/v1/roles')->assertOk();

        $this->assertSame(['admin', 'cashier', 'inventory_manager'], array_column($response->json('data'), 'name'));
        $cashier = collect($response->json('data'))->firstWhere('name', 'cashier');
        $this->assertContains(['name' => 'sales.create', 'label' => 'إنشاء فاتورة بيع'], $cashier['permissions']);
    }

    #[Test]
    public function an_admin_revokes_and_restores_a_lost_device(): void
    {
        $admin = $this->userWithRole(Roles::ADMIN);
        $cashier = $this->userWithRole(Roles::CASHIER);
        $lost = app(DeviceRegistrar::class)->register($cashier, ['uuid' => (string) Str::uuid(), 'name' => 'Lost phone']);
        $cashier->createToken(DeviceRegistrar::tokenName($lost));

        $this->actingAsDevice($admin);
        $current = Device::query()->latest('id')->first();

        $this->getJson('/api/v1/devices')->assertOk()->assertJsonCount(2, 'data');

        $this->postJson("/api/v1/devices/{$current->id}/revoke")->assertUnprocessable();

        $this->postJson("/api/v1/devices/{$lost->id}/revoke")->assertOk()->assertJsonPath('data.code', $lost->code);
        $this->assertNotNull($lost->fresh()->revoked_at);
        $this->assertSame(0, $cashier->tokens()->count());

        $this->postJson("/api/v1/devices/{$lost->id}/restore")->assertOk()->assertJsonPath('data.revoked_at', null);
    }

    #[Test]
    public function users_of_another_branch_are_not_reachable(): void
    {
        $this->actingAsRole(Roles::ADMIN);
        $stranger = User::factory()->create(['branch_id' => $this->otherBranchId()]);

        $this->patchJson("/api/v1/users/{$stranger->id}", ['name' => 'x'])->assertNotFound();
    }

    private function otherBranchId(): int
    {
        return \App\Models\Branch::query()->create([
            'name_ar' => 'فرع آخر', 'timezone' => 'Asia/Hebron', 'currency_code' => 'ILS',
        ])->id;
    }
}
