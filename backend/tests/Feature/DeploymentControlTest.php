<?php

namespace Tests\Feature;

use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Deployment control panel coverage: the migration modes and the editable
 * backend hosting URLs (APP_URL, CORS and Sanctum domains).
 *
 * The panel is only reachable while an administrator has Deployment Management
 * switched on, so the suite enables it for the duration of each test.
 */
class DeploymentControlTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $staff;
    private string $environmentPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);

        $this->superAdmin = User::factory()->create(['is_active' => true]);
        $this->superAdmin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $this->staff = User::factory()->create(['is_active' => true]);
        $this->staff->roles()->attach(Role::where('slug', 'admin')->firstOrFail());

        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'true', 'deployment');

        // Point the writable .env at a throwaway directory so the suite never
        // touches the real backend environment file.
        $this->environmentPath = sys_get_temp_dir().'/sd-env-'.Str::random(10);
        mkdir($this->environmentPath);
        file_put_contents($this->environmentPath.'/.env', implode(PHP_EOL, [
            'APP_NAME="Special Delicacies"',
            'APP_URL=https://old-api.test',
            'CORS_ALLOWED_ORIGINS=https://old-front.test',
            'SANCTUM_STATEFUL_DOMAINS=old-front.test',
            'DB_PASSWORD=keep-me',
            '',
        ]));

        app()->useEnvironmentPath($this->environmentPath);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->environmentPath.'/.*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->environmentPath)) {
            rmdir($this->environmentPath);
        }

        parent::tearDown();
    }

    public function test_normal_migration_mode_runs_pending_migrations(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/v1/admin/deployment/migrate', [
            'mode' => 'normal',
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk();

        $this->assertSame('normal', $response->json('data.mode'));
        $this->assertTrue($response->json('success'));
        $this->assertIsArray($response->json('data.remaining'));
    }

    public function test_normal_mode_supplies_the_production_confirmation_flag(): void
    {
        // Laravel refuses to migrate in production without --force, and an HTTP
        // request cannot answer the prompt, so the server supplies the flag.
        $this->app['env'] = 'production';
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/v1/admin/deployment/migrate', [
            'mode' => 'normal',
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk();

        $this->assertTrue($response->json('data.forced'));
    }

    public function test_force_migration_mode_is_available(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->postJson('/api/v1/admin/deployment/migrate', [
            'mode' => 'force',
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk()->assertJsonPath('data.mode', 'force');
    }

    public function test_non_super_admin_cannot_read_or_write_hosting_urls(): void
    {
        Sanctum::actingAs($this->staff);

        $this->getJson('/api/v1/admin/deployment-settings')->assertForbidden();
        $this->putJson('/api/v1/admin/deployment-settings', [
            'app_url' => 'https://new-api.test',
            'cors_allowed_origins' => 'https://new-front.test',
            'sanctum_stateful_domains' => 'new-front.test',
        ])->assertForbidden();
    }

    public function test_disabling_deployment_hides_the_hosting_urls(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $this->getJson('/api/v1/admin/deployment-settings')->assertOk();

        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'false', 'deployment');

        $this->getJson('/api/v1/admin/deployment-settings')->assertNotFound();
    }

    public function test_super_admin_reads_the_current_hosting_urls(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->getJson('/api/v1/admin/deployment-settings')
            ->assertOk()
            ->assertJsonPath('data.app_url', 'https://old-api.test')
            ->assertJsonPath('data.cors_allowed_origins', 'https://old-front.test')
            ->assertJsonPath('data.sanctum_stateful_domains', 'old-front.test');
    }

    public function test_super_admin_updates_hosting_urls_and_other_env_keys_are_preserved(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->putJson('/api/v1/admin/deployment-settings', [
            'app_url' => 'https://new-api.test/',
            'cors_allowed_origins' => 'https://new-front.test, https://new-api.test',
            'sanctum_stateful_domains' => 'new-front.test,new-api.test',
        ])
            ->assertOk()
            ->assertJsonPath('data.app_url', 'https://new-api.test')
            ->assertJsonPath('data.cors_allowed_origins', 'https://new-front.test,https://new-api.test')
            ->assertJsonPath('data.sanctum_stateful_domains', 'new-front.test,new-api.test');

        $contents = file_get_contents($this->environmentPath.'/.env');
        $this->assertStringContainsString('APP_URL=https://new-api.test', $contents);
        $this->assertStringContainsString('CORS_ALLOWED_ORIGINS=https://new-front.test,https://new-api.test', $contents);
        $this->assertStringContainsString('SANCTUM_STATEFUL_DOMAINS=new-front.test,new-api.test', $contents);
        $this->assertStringContainsString('DB_PASSWORD=keep-me', $contents);
    }

    public function test_super_admin_updates_the_frontend_and_reverb_endpoints(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->putJson('/api/v1/admin/deployment-settings', [
            'app_url' => 'https://api.test',
            'cors_allowed_origins' => 'https://front.test',
            'sanctum_stateful_domains' => 'front.test',
            'frontend_url' => 'https://front.test/',
            'reverb_host' => 'ws.test',
            'reverb_port' => 6001,
            'reverb_scheme' => 'https',
        ])
            ->assertOk()
            ->assertJsonPath('data.frontend_url', 'https://front.test')
            ->assertJsonPath('data.reverb_host', 'ws.test')
            ->assertJsonPath('data.reverb_port', '6001')
            ->assertJsonPath('data.reverb_scheme', 'https');

        $contents = file_get_contents($this->environmentPath.'/.env');
        $this->assertStringContainsString('FRONTEND_URL=https://front.test', $contents);
        $this->assertStringContainsString('REVERB_HOST=ws.test', $contents);
        $this->assertStringContainsString('REVERB_PORT=6001', $contents);
        $this->assertStringContainsString('REVERB_SCHEME=https', $contents);
        $this->assertStringContainsString('DB_PASSWORD=keep-me', $contents);
    }

    public function test_an_invalid_reverb_endpoint_is_rejected(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->putJson('/api/v1/admin/deployment-settings', [
            'app_url' => 'https://api.test',
            'cors_allowed_origins' => 'https://front.test',
            'sanctum_stateful_domains' => 'front.test',
            'reverb_host' => 'http://ws.test',
            'reverb_port' => 70000,
            'reverb_scheme' => 'wss',
        ])->assertStatus(422)->assertJsonValidationErrors(['reverb_host', 'reverb_port', 'reverb_scheme']);

        $contents = file_get_contents($this->environmentPath.'/.env');
        $this->assertStringNotContainsString('REVERB_HOST', $contents);
    }

    public function test_invalid_origins_are_rejected_without_touching_the_env_file(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->putJson('/api/v1/admin/deployment-settings', [
            'app_url' => 'https://new-api.test',
            'cors_allowed_origins' => 'new-front.test',
            'sanctum_stateful_domains' => 'bad domain!',
        ])->assertStatus(422)->assertJsonValidationErrors(['cors_allowed_origins', 'sanctum_stateful_domains']);

        $this->putJson('/api/v1/admin/deployment-settings', [
            'app_url' => 'not-a-url',
            'cors_allowed_origins' => 'https://new-front.test',
            'sanctum_stateful_domains' => 'new-front.test',
        ])->assertStatus(422)->assertJsonValidationErrors(['app_url']);

        $contents = file_get_contents($this->environmentPath.'/.env');
        $this->assertStringContainsString('APP_URL=https://old-api.test', $contents);
    }
}
