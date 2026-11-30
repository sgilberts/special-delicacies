<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginErrorMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_unknown_email_is_reported_separately_from_a_wrong_password(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'missing@example.test',
            'password' => 'correct horse battery',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No account found with that email address.');
    }

    public function test_wrong_password_is_reported_separately_from_an_unknown_email(): void
    {
        $user = User::factory()->create(['email' => 'staff@example.test', 'password' => bcrypt('correct horse battery')]);
        $user->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'wrong password',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Incorrect password. Please try again.');
    }
}
