<?php

namespace Tests\Feature;

use App\Models\DeploymentOperation;
use App\Models\Permission;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Initial deployment from the server console. It must work before any
 * administrator account exists and must be safe to retry.
 */
class DeploymentInstallCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_reports_the_deployment_without_changing_it(): void
    {
        $this->artisan('deploy:install', ['--status' => true])
            ->expectsOutputToContain('Migrations pending')
            ->assertExitCode(0);

        $this->assertNull(RestaurantSetting::getValue(DeploymentService::SETTING_INITIALIZED));
    }

    /**
     * Status is the first command an operator runs on a brand-new database,
     * where the application's own tables do not exist yet.
     */
    public function test_status_reports_an_unmigrated_database_without_throwing(): void
    {
        Schema::drop('restaurant_settings');
        Schema::drop('deployment_operations');

        $this->artisan('deploy:install', ['--status' => true])
            ->expectsOutputToContain('Bootstrap available')
            ->assertExitCode(0);

        $status = app(DeploymentService::class)->status();
        $this->assertFalse($status['initialized']);
        $this->assertFalse($status['management_enabled']);
        $this->assertTrue($status['bootstrap_available']);
        $this->assertSame([], $status['operations']);
        $this->assertCount(count(DeploymentService::SEEDERS), $status['seeders']);
    }

    public function test_install_completes_without_an_administrator_account(): void
    {
        User::query()->delete();

        $this->artisan('deploy:install', ['--force' => true])->assertExitCode(0);

        $this->assertNotNull(RestaurantSetting::getValue(DeploymentService::SETTING_INITIALIZED));
        $this->assertSame('true', RestaurantSetting::getValue(DeploymentService::SETTING_ENABLED));
        $this->assertGreaterThan(0, Role::count());
        $this->assertGreaterThan(0, Permission::count());

        $operation = DeploymentOperation::query()->where('action', 'install')->latest('id')->first();
        $this->assertNotNull($operation);
        $this->assertSame(DeploymentOperation::STATUS_SUCCESS, $operation->status);
        // Pre-authentication work is recorded as a system event, never as a
        // fabricated administrator.
        $this->assertSame(DeploymentOperation::ACTOR_SYSTEM, $operation->actor_type);
        $this->assertNull($operation->actor_id);
    }

    public function test_install_is_safe_to_retry_without_duplicating_records(): void
    {
        $this->artisan('deploy:install', ['--force' => true])->assertExitCode(0);
        $roles = Role::count();
        $permissions = Permission::count();
        $settings = RestaurantSetting::count();

        $this->artisan('deploy:install', ['--force' => true])->assertExitCode(0);

        $this->assertSame($roles, Role::count());
        $this->assertSame($permissions, Permission::count());
        $this->assertSame($settings, RestaurantSetting::count());
    }

    public function test_install_with_accounts_creates_the_super_administrator_only_once(): void
    {
        User::query()->delete();

        $this->artisan('deploy:install', ['--force' => true, '--with-accounts' => true])->assertExitCode(0);
        $admins = User::where('email', 'super-admin@special-delicacies.local')->count();
        $this->assertSame(1, $admins);

        $this->artisan('deploy:install', ['--force' => true, '--with-accounts' => true])->assertExitCode(0);
        $this->assertSame(1, User::where('email', 'super-admin@special-delicacies.local')->count());
    }

    public function test_install_marks_the_application_initialised_for_the_status_endpoint(): void
    {
        $this->artisan('deploy:install', ['--force' => true])->assertExitCode(0);

        $service = app(DeploymentService::class);
        $this->assertTrue($service->initialized());
        $this->assertTrue($service->managementEnabled());
        $this->assertSame(0, $service->migrations()['pending_count']);
    }
}
