<?php

namespace Tests\Feature;

use App\Models\AccountSecurityEvent;
use App\Models\Role;
use App\Models\TwoFactorSetting;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\InteractsWithTwoFactor;
use Tests\TestCase;

class TwoFactorStaffTest extends TestCase
{
    use InteractsWithTwoFactor;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->admin = User::factory()->create([
            'email' => 'two-factor-admin@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $this->admin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());
    }

    public function test_password_alone_does_not_issue_a_staff_session(): void
    {
        $staff = $this->unenrolledStaff();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()
            ->assertJsonPath('data.two_factor_enrollment_required', true)
            ->assertJsonStructure(['data' => ['challenge' => ['challenge_id', 'token', 'expires_at']]]);

        $this->assertNull($login->json('data.token'));
        $this->assertNull($login->json('data.user'));
    }

    public function test_super_administrator_is_not_exempt_from_mandatory_enrollment(): void
    {
        $staff = $this->unenrolledStaff('super-admin');

        $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonPath('data.two_factor_enrollment_required', true);
    }

    public function test_unenrolled_staff_cannot_reach_protected_admin_endpoints(): void
    {
        $staff = $this->unenrolledStaff();
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/admin/menu/overview')
            ->assertForbidden()
            ->assertJsonPath('code', 'two_factor_enrollment_required');

        // The session and enrollment endpoints stay reachable so the account
        // can complete the required setup.
        $this->getJson('/api/v1/auth/me')->assertOk();
        $this->getJson('/api/v1/auth/two-factor')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_mandatory_enrollment_completes_the_paused_sign_in(): void
    {
        $staff = $this->unenrolledStaff('super-admin');
        $challenge = $this->startEnrollmentChallenge($staff);

        $provision = $this->postJson('/api/v1/auth/2fa/enrollment/provision', $challenge)->assertOk();
        $secret = $provision->json('data.secret');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $provision->json('data.qr_svg'));
        $this->assertStringStartsWith('otpauth://totp/', $provision->json('data.otpauth_url'));

        $confirmed = $this->postJson('/api/v1/auth/2fa/enrollment/confirm', array_merge($challenge, [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ]))->assertOk();

        $token = $confirmed->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertCount(10, $confirmed->json('data.recovery_codes'));
        $this->assertTrue($staff->fresh()->hasEnabledTwoFactor());

        $this->asToken($token)
            ->getJson('/api/v1/admin/menu/overview')->assertOk();
    }

    public function test_wrong_enrollment_code_does_not_activate_two_factor(): void
    {
        $staff = $this->unenrolledStaff();
        $challenge = $this->startEnrollmentChallenge($staff);
        $this->postJson('/api/v1/auth/2fa/enrollment/provision', $challenge)->assertOk();

        $this->postJson('/api/v1/auth/2fa/enrollment/confirm', array_merge($challenge, ['code' => '000000']))
            ->assertStatus(422)->assertJsonValidationErrors('code');

        $this->assertFalse($staff->fresh()->hasEnabledTwoFactor());
    }

    public function test_enrolled_staff_must_pass_the_second_factor(): void
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->admin->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonPath('data.two_factor_required', true);

        $this->assertNull($login->json('data.token'));
        $challenge = $login->json('data.challenge');

        $this->postJson('/api/v1/auth/2fa/verify', [
            'challenge_id' => $challenge['challenge_id'],
            'token' => $challenge['token'],
            'code' => $this->currentTotp($this->admin),
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token', 'user' => ['email', 'roles']]]);
    }

    public function test_invalid_authenticator_code_is_rejected(): void
    {
        $challenge = $this->startStaffChallenge();

        $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, ['code' => '999999']))
            ->assertStatus(422)->assertJsonPath('code', 'two_factor_invalid_code');
    }

    public function test_pending_challenge_cannot_be_used_as_a_bearer_token(): void
    {
        $challenge = $this->startStaffChallenge();

        $this->asToken($challenge['token'])
            ->getJson('/api/v1/admin/menu/overview')
            ->assertUnauthorized();
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $challenge = $this->startStaffChallenge();
        $this->travel(6)->minutes();

        $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, [
            'code' => $this->currentTotp($this->admin),
        ]))->assertStatus(422)->assertJsonValidationErrors('challenge');
    }

    public function test_recovery_code_completes_staff_login_once(): void
    {
        $codes = $this->recoveryCodesFor($this->admin);

        $challenge = $this->startStaffChallenge();
        $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, ['recovery_code' => $codes[0]]))
            ->assertOk()->assertJsonPath('data.recovery_codes_remaining', 9);

        $challenge = $this->startStaffChallenge();
        $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, ['recovery_code' => $codes[0]]))
            ->assertStatus(422);
    }

    public function test_rbac_remains_enforced_after_two_factor(): void
    {
        $waiter = User::factory()->create([
            'email' => 'two-factor-waiter@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->firstOrFail());

        $token = $this->loginStaff($waiter, 'correct-horse-2026')->assertOk()->json('data.token');

        $this->asToken($token)
            ->getJson('/api/v1/admin/financials/payment-allocations/payments')
            ->assertForbidden();
    }

    public function test_trusted_device_skips_the_second_factor_only_after_success(): void
    {
        $challenge = $this->startStaffChallenge();

        $verified = $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, [
            'code' => $this->currentTotp($this->admin),
            'trust_device' => true,
        ]))->assertOk();

        $cookie = $verified->getCookie('sd_2fa_trusted_staff', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());

        $again = $this->withCredentials()->withUnencryptedCookie('sd_2fa_trusted_staff', rawurldecode($cookie->getValue()))
            ->postJson('/api/v1/auth/login', [
                'email' => $this->admin->email,
                'password' => 'correct-horse-2026',
            ])->assertOk();

        $this->assertNotEmpty($again->json('data.token'));
        $this->assertNull($again->json('data.two_factor_required'));
    }

    public function test_expired_trusted_device_requires_the_second_factor(): void
    {
        $cookie = $this->trustCurrentBrowser();

        $this->travel(31)->days();

        $this->withCredentials()->withUnencryptedCookie('sd_2fa_trusted_staff', $cookie)
            ->postJson('/api/v1/auth/login', [
                'email' => $this->admin->email,
                'password' => 'correct-horse-2026',
            ])->assertOk()->assertJsonPath('data.two_factor_required', true);
    }

    public function test_revoked_trusted_device_requires_the_second_factor(): void
    {
        $cookie = $this->trustCurrentBrowser();

        $token = $this->loginStaff($this->admin, 'correct-horse-2026')->json('data.token');
        $deviceId = $this->asToken($token)
            ->getJson('/api/v1/auth/two-factor/devices')
            ->assertOk()
            ->json('data.devices.0.id');

        $this->asToken($token)
            ->deleteJson('/api/v1/auth/two-factor/devices/'.$deviceId)
            ->assertOk()->assertJsonPath('data.devices', []);

        $this->withCredentials()->withUnencryptedCookie('sd_2fa_trusted_staff', $cookie)
            ->postJson('/api/v1/auth/login', [
                'email' => $this->admin->email,
                'password' => 'correct-horse-2026',
            ])->assertOk()->assertJsonPath('data.two_factor_required', true);
    }

    public function test_password_change_revokes_trusted_devices(): void
    {
        $this->trustCurrentBrowser();

        $token = $this->loginStaff($this->admin, 'correct-horse-2026')->json('data.token');

        $this->asToken($token)
            ->postJson('/api/v1/auth/profile', [
                'current_password' => 'correct-horse-2026',
                'new_password' => 'brand-new-password-2026',
                'new_password_confirmation' => 'brand-new-password-2026',
            ])->assertOk();

        $this->assertSame(0, DB::table('two_factor_trusted_devices')->count());
    }

    public function test_administrative_recovery_requires_permission_and_is_audited(): void
    {
        $target = User::factory()->create([
            'email' => 'recovery-target@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $target->roles()->attach(Role::where('slug', 'waiter-waitress')->firstOrFail());

        $adminToken = $this->loginStaff($this->admin, 'correct-horse-2026')->json('data.token');

        $this->asToken($adminToken)
            ->getJson('/api/v1/admin/staff/'.$target->id.'/two-factor')
            ->assertOk()->assertJsonPath('data.enabled', true)->assertJsonMissingPath('data.secret');

        $this->asToken($adminToken)
            ->postJson('/api/v1/admin/staff/'.$target->id.'/two-factor/reset', ['reason' => 'Lost phone, identity confirmed at the counter.'])
            ->assertOk()->assertJsonPath('data.enabled', false);

        $this->assertFalse($target->fresh()->hasEnabledTwoFactor());
        $this->assertSame(0, $target->tokens()->count());

        $event = AccountSecurityEvent::query()->where('user_id', $target->id)->where('event', 'two_factor_admin_recovery')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $event->actor_user_id);
        $this->assertStringContainsString('Lost phone', (string) $event->reason);

        // A staff member without staff.manage cannot perform the reset.
        $waiter = User::factory()->create(['password' => bcrypt('correct-horse-2026'), 'is_active' => true]);
        $waiter->roles()->attach(Role::where('slug', 'waiter-waitress')->firstOrFail());
        $waiterToken = $this->loginStaff($waiter, 'correct-horse-2026')->json('data.token');

        $this->asToken($waiterToken)
            ->postJson('/api/v1/admin/staff/'.$target->id.'/two-factor/reset', ['reason' => 'Trying a recovery without permission.'])
            ->assertForbidden();
    }

    public function test_repeated_verification_attempts_are_rate_limited(): void
    {
        $challenge = $this->startStaffChallenge();

        $statuses = [];
        for ($attempt = 0; $attempt < 9; $attempt++) {
            $statuses[] = $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, ['code' => '000000']))->status();
        }

        $this->assertContains(429, $statuses, 'Repeated verification attempts should be rate limited: '.implode(',', $statuses));
    }

    /** @return array{challenge_id:string, token:string} */
    private function startStaffChallenge(): array
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $this->admin->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonPath('data.two_factor_required', true)->json('data.challenge');
    }

    /** @return array{challenge_id:string, token:string} */
    private function startEnrollmentChallenge(User $staff): array
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => 'correct-horse-2026',
        ])->assertOk()->assertJsonPath('data.two_factor_enrollment_required', true)->json('data.challenge');
    }

    private function trustCurrentBrowser(): string
    {
        $challenge = $this->startStaffChallenge();

        $response = $this->postJson('/api/v1/auth/2fa/verify', array_merge($challenge, [
            'code' => $this->currentTotp($this->admin),
            'trust_device' => true,
        ]))->assertOk();

        return rawurldecode($response->getCookie('sd_2fa_trusted_staff', false)->getValue());
    }

    /** @return list<string> */
    private function recoveryCodesFor(User $staff): array
    {
        $token = $this->loginStaff($staff, 'correct-horse-2026')->json('data.token');

        return $this->asToken($token)
            ->postJson('/api/v1/auth/two-factor/recovery-codes', ['password' => 'correct-horse-2026'])
            ->assertOk()->json('data.recovery_codes');
    }

    /** Forget the cached guard so a new token is resolved like a fresh request. */
    private function asToken(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function unenrolledStaff(string $role = 'waiter-waitress'): User
    {
        $staff = User::factory()->create([
            'email' => 'unenrolled-'.$role.'@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $staff->roles()->attach(Role::where('slug', $role)->firstOrFail());

        TwoFactorSetting::query()
            ->where('authenticatable_type', $staff->getMorphClass())
            ->where('authenticatable_id', $staff->id)
            ->delete();

        return $staff;
    }
}
