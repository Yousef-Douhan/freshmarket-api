<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use AuthenticatesApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
    }

    #[Test]
    public function a_successful_write_is_logged_with_who_and_what_but_never_the_password(): void
    {
        $admin = $this->actingAsRole(Roles::ADMIN);

        $this->postJson('/api/v1/users', [
            'name' => 'سامي', 'username' => 'sami', 'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1', 'role' => Roles::CASHIER,
        ])->assertCreated();

        $log = AuditLog::query()->where('action', 'users.store')->sole();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertNotNull($log->device_id);
        $this->assertSame('users', $log->category);
        $this->assertSame('User', $log->subject_type);
        $this->assertSame('sami', $log->reference);
        $this->assertSame('سامي', $log->properties['name']);
        $this->assertArrayNotHasKey('password', $log->properties);
        $this->assertArrayNotHasKey('password_confirmation', $log->properties);
    }

    #[Test]
    public function failed_requests_and_reads_are_not_logged(): void
    {
        $this->actingAsRole(Roles::ADMIN);

        $this->postJson('/api/v1/users', ['name' => ''])->assertUnprocessable();
        $this->getJson('/api/v1/users')->assertOk();

        $this->assertSame(0, AuditLog::count());
    }

    #[Test]
    public function a_login_is_logged_for_the_user_who_logged_in(): void
    {
        $user = User::factory()->create(['username' => 'cashier9', 'password' => 'cashier-pass']);
        $user->assignRole(Roles::CASHIER);
        RateLimiter::clear('cashier9|127.0.0.1');

        $this->postJson('/api/v1/auth/login', [
            'login' => 'cashier9', 'password' => 'cashier-pass',
            'device' => ['uuid' => (string) Str::uuid(), 'name' => 'Phone', 'platform' => 'web'],
        ])->assertOk();

        $log = AuditLog::query()->where('action', 'auth.login')->sole();
        $this->assertSame($user->id, $log->user_id);
        $this->assertNotNull($log->device_id);
        $this->assertArrayNotHasKey('password', $log->properties ?? []);
    }

    #[Test]
    public function only_audit_view_can_read_the_log_and_it_filters(): void
    {
        $admin = $this->userWithRole(Roles::ADMIN);
        $this->actingAsDevice($admin);
        $this->postJson('/api/v1/expense-categories', ['name_ar' => 'كهرباء المحل'])->assertSuccessful();

        $this->getJson('/api/v1/audit-logs')->assertOk()
            ->assertJsonPath('data.0.action', 'expense-categories.store')
            ->assertJsonPath('data.0.label', 'إضافة نوع مصروف')
            ->assertJsonPath('data.0.user.name', $admin->name);

        $this->getJson('/api/v1/audit-logs?category=sales')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAsRole(Roles::CASHIER);
        $this->getJson('/api/v1/audit-logs')->assertForbidden();
    }
}
