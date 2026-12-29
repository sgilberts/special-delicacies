<?php

namespace Tests\Feature\Security;

use App\Models\AccountLoginSession;
use App\Models\AccountSecurityAlert;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

class AdministrativeSecurityTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);
    }

    public function test_a_super_administrator_can_read_login_activity(): void
    {
        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        $adminToken = $this->token($this->signInStaff($this->staff('super-admin'))->assertOk());

        $this->withToken($adminToken)
            // The administrator's own sign-in is newer, so list customers only.
            ->getJson('/api/v1/admin/security/login-activity?account_type=customer')
            ->assertOk()
            ->assertJsonPath('data.can_view_sensitive', true)
            ->assertJsonPath('data.events.0.account.name', 'Ama Mensah')
            ->assertJsonPath('data.events.0.account.type', 'customer');
    }

    public function test_staff_without_the_permission_cannot_read_security_monitoring(): void
    {
        $token = $this->token($this->signInStaff($this->staff('waiter-waitress'))->assertOk());

        $this->withToken($token)->getJson('/api/v1/admin/security/login-activity')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/security/sessions')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/security/alerts')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/security/devices')->assertForbidden();
    }

    public function test_an_ordinary_administrator_is_not_granted_security_permissions_by_the_seeder(): void
    {
        $admin = Role::query()->where('slug', 'admin')->sole();

        $this->assertSame(0, $admin->permissions()->where('slug', 'like', 'security.%')->count());
    }

    public function test_raw_ip_addresses_require_the_sensitive_permission(): void
    {
        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        $viewerToken = $this->token($this->signInStaff($this->viewer())->assertOk());

        $masked = $this->withToken($viewerToken)
            ->getJson('/api/v1/admin/security/login-activity')
            ->assertOk();

        $this->assertFalse($masked->json('data.can_view_sensitive'));
        $this->assertStringContainsString('•••', (string) $masked->json('data.events.0.ip'));

        $adminToken = $this->token($this->signInStaff($this->staff('super-admin'))->assertOk());

        $raw = $this->withToken($adminToken)
            ->getJson('/api/v1/admin/security/login-activity')
            ->assertOk();

        $this->assertTrue($raw->json('data.can_view_sensitive'));
        $this->assertSame('127.0.0.1', $raw->json('data.events.0.ip'));
    }

    public function test_an_administrator_can_revoke_a_session_and_the_action_is_audited(): void
    {
        $customer = $this->makeCustomer();
        $customerToken = $this->token($this->signInCustomer($customer)->assertOk());
        $session = AccountLoginSession::query()->sole();

        $adminToken = $this->token($this->signInStaff($this->staff('super-admin'))->assertOk());

        $this->withToken($adminToken)
            ->deleteJson('/api/v1/admin/security/sessions/'.$session->id)
            ->assertOk()
            ->assertJsonPath('data.revoked', true);

        $this->withToken($customerToken)->getJson('/api/v1/customer/profile')->assertUnauthorized();

        $this->assertDatabaseHas('account_security_events', [
            'event' => 'login_session_revoked_by_staff',
            'customer_id' => $customer->id,
        ]);
    }

    public function test_reviewing_an_alert_requires_the_manage_permission(): void
    {
        $customer = $this->makeCustomer();
        $this->signInCustomer($customer)->assertOk();

        $alert = AccountSecurityAlert::query()->where('type', AccountSecurityAlert::TYPE_NEW_DEVICE)->sole();

        $viewerToken = $this->token($this->signInStaff($this->viewer())->assertOk());

        $this->withToken($viewerToken)
            ->postJson('/api/v1/admin/security/alerts/'.$alert->id.'/review', ['status' => 'reviewed'])
            ->assertForbidden();

        $adminToken = $this->token($this->signInStaff($this->staff('super-admin'))->assertOk());

        $this->withToken($adminToken)
            ->postJson('/api/v1/admin/security/alerts/'.$alert->id.'/review', [
                'status' => 'reviewed',
                'notes' => 'Called the account holder; the sign-in was theirs.',
            ])
            ->assertOk()
            ->assertJsonPath('data.alert.status', 'reviewed')
            ->assertJsonPath('data.alert.review_notes', 'Called the account holder; the sign-in was theirs.');

        $this->assertNotNull($alert->fresh()->reviewed_at);
        $this->assertNotNull($alert->fresh()->reviewed_by_user_id);
    }

    public function test_blocked_devices_are_visible_with_the_device_permission(): void
    {
        $customer = $this->makeCustomer();
        $login = $this->signInCustomer($customer)->assertOk();
        $device = \App\Models\AccountDevice::query()->sole();

        $this->withToken($this->token($login))
            ->postJson('/api/v1/customer/security/devices/'.$device->id.'/block', ['password' => 'correct-horse-2026'])
            ->assertOk();

        $adminToken = $this->token($this->signInStaff($this->staff('super-admin'))->assertOk());

        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/security/blocked-devices')
            ->assertOk()
            ->assertJsonPath('data.blocks.0.active', true)
            ->assertJsonPath('data.blocks.0.account.id', $customer->id);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'-'.bin2hex(random_bytes(3)).'@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('slug', $role)->sole());

        return $user;
    }

    private function viewer(): User
    {
        $role = Role::create([
            'name' => 'Security Viewer',
            'slug' => 'security-viewer',
            'description' => 'Read-only security monitoring.',
        ]);
        $role->permissions()->attach(
            Permission::query()->where('slug', 'security.login_activity.view')->sole()->id
        );

        $user = User::factory()->create([
            'email' => 'viewer-'.bin2hex(random_bytes(3)).'@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $user->roles()->attach($role);

        return $user;
    }
}
