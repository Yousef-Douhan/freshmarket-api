<?php

namespace Tests\Feature\Auth;

use App\Models\Device;
use App\Models\User;
use App\Services\Auth\DeviceRegistrar;
use Database\Seeders\BranchSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([BranchSeeder::class, RolesAndPermissionsSeeder::class]);

        $this->cashier = User::factory()->create([
            'username' => 'cashier1',
            'phone' => '0599000111',
            'password' => 'secret-pass',
        ]);
        $this->cashier->assignRole(RolesAndPermissionsSeeder::CASHIER);

        RateLimiter::clear('cashier1|127.0.0.1');
    }

    #[Test]
    public function a_user_logs_in_and_the_device_gets_a_code(): void
    {
        $uuid = (string) Str::uuid();

        $response = $this->login('cashier1', 'secret-pass', $uuid);

        $response->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.device.uuid', $uuid)
            ->assertJsonPath('data.device.code', 'A01')
            ->assertJsonPath('data.user.username', 'cashier1')
            ->assertJsonPath('data.user.roles', ['cashier'])
            ->assertJsonPath('data.user.branch.currency_code', 'ILS');

        $this->assertContains('sales.create', $response->json('data.user.permissions'));
        $this->assertNotContains('prices.update', $response->json('data.user.permissions'));
        $this->assertNotEmpty($response->json('data.token'));
    }

    #[Test]
    public function a_user_can_log_in_with_phone_number(): void
    {
        $this->login('0599000111', 'secret-pass')->assertOk();
    }

    #[Test]
    public function each_new_device_gets_the_next_code_and_the_same_device_keeps_its_code(): void
    {
        $first = (string) Str::uuid();

        $this->login('cashier1', 'secret-pass', $first)->assertJsonPath('data.device.code', 'A01');
        $this->login('cashier1', 'secret-pass')->assertJsonPath('data.device.code', 'A02');
        $this->login('cashier1', 'secret-pass', $first)->assertJsonPath('data.device.code', 'A01');

        $this->assertSame(2, Device::count());
    }

    #[Test]
    public function logging_in_again_on_the_same_device_replaces_the_old_token(): void
    {
        $uuid = (string) Str::uuid();

        $oldToken = $this->login('cashier1', 'secret-pass', $uuid)->json('data.token');
        $this->login('cashier1', 'secret-pass', $uuid)->assertOk();

        $this->assertSame(1, $this->cashier->tokens()->count());
        $this->withToken($oldToken)->getJson('/api/v1/me')->assertUnauthorized();
    }

    #[Test]
    public function wrong_password_and_unknown_user_get_the_same_message(): void
    {
        $wrong = $this->login('cashier1', 'wrong');
        $unknown = $this->login('nobody', 'secret-pass');

        $wrong->assertUnprocessable()->assertJsonValidationErrors('login');
        $unknown->assertUnprocessable();
        $this->assertSame($wrong->json('errors.login'), $unknown->json('errors.login'));
        $this->assertSame(0, Device::count(), 'لا يُسجَّل جهاز قبل نجاح الدخول');
    }

    #[Test]
    public function an_inactive_user_cannot_log_in(): void
    {
        $this->cashier->update(['is_active' => false]);

        $this->login('cashier1', 'secret-pass')->assertUnprocessable();
    }

    #[Test]
    public function me_returns_the_user_and_the_device(): void
    {
        $uuid = (string) Str::uuid();
        $token = $this->login('cashier1', 'secret-pass', $uuid)->json('data.token');

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', 'cashier1')
            ->assertJsonPath('data.device.uuid', $uuid);
    }

    #[Test]
    public function me_requires_a_token(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    #[Test]
    public function a_revoked_device_is_locked_out_immediately_and_cannot_log_in_again(): void
    {
        $uuid = (string) Str::uuid();
        $token = $this->login('cashier1', 'secret-pass', $uuid)->json('data.token');

        app(DeviceRegistrar::class)->revoke(Device::where('uuid', $uuid)->sole());
        $this->forgetAuth();

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->login('cashier1', 'secret-pass', $uuid)
            ->assertForbidden()
            ->assertJsonPath('code', 'device_revoked');
    }

    #[Test]
    public function deactivating_a_user_blocks_their_existing_token(): void
    {
        $token = $this->login('cashier1', 'secret-pass')->json('data.token');

        $this->cashier->update(['is_active' => false]);
        $this->forgetAuth();

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'user_inactive');
    }

    #[Test]
    public function logout_deletes_only_this_device_token(): void
    {
        $tokenA = $this->login('cashier1', 'secret-pass')->json('data.token');
        $tokenB = $this->login('cashier1', 'secret-pass')->json('data.token');

        $this->withToken($tokenA)->postJson('/api/v1/auth/logout')->assertOk();
        $this->forgetAuth();

        $this->withToken($tokenA)->getJson('/api/v1/me')->assertUnauthorized();
        $this->forgetAuth();
        $this->withToken($tokenB)->getJson('/api/v1/me')->assertOk();
    }

    #[Test]
    public function login_is_rate_limited_to_five_attempts_per_minute(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('cashier1', 'wrong')->assertUnprocessable();
        }

        $this->login('cashier1', 'secret-pass')
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_attempts');
    }

    #[Test]
    public function device_data_is_validated(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'login' => 'cashier1',
            'password' => 'secret-pass',
            'device' => ['uuid' => 'not-a-uuid', 'platform' => 'windows'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['device.uuid', 'device.name', 'device.platform']);
    }

    private function login(string $login, string $password, ?string $uuid = null): TestResponse
    {
        $this->forgetAuth();

        return $this->postJson('/api/v1/auth/login', [
            'login' => $login,
            'password' => $password,
            'device' => [
                'uuid' => $uuid ?? (string) Str::uuid(),
                'name' => 'Samsung A54',
                'platform' => 'android',
                'app_version' => '1.0.0',
            ],
        ]);
    }

    /** Laravel يحتفظ بالمستخدم المصادَق بين الطلبات داخل نفس الاختبار؛ نمسحه لنحاكي طلباً جديداً حقيقياً. */
    private function forgetAuth(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
