<?php

namespace Tests\Feature\Auth;

use Database\Seeders\RolesAndPermissionsSeeder as Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AuthenticatesApi;
use Tests\TestCase;

class PinTest extends TestCase
{
    use AuthenticatesApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBasics();
    }

    #[Test]
    public function a_user_sets_a_pin_with_the_current_password(): void
    {
        $user = $this->userWithRole(Roles::ADMIN); // كلمة مرور المصنع: password
        $this->actingAsDevice($user);

        $this->putJson('/api/v1/me/pin', ['current_password' => 'wrong', 'pin' => '4826', 'pin_confirmation' => '4826'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->putJson('/api/v1/me/pin', ['current_password' => 'password', 'pin' => '1111', 'pin_confirmation' => '1111'])
            ->assertUnprocessable()->assertJsonValidationErrors('pin');

        $this->putJson('/api/v1/me/pin', ['current_password' => 'password', 'pin' => '4826', 'pin_confirmation' => '4826'])
            ->assertOk();

        $this->getJson('/api/v1/me')->assertJsonPath('data.user.has_pin', true);
    }
}
