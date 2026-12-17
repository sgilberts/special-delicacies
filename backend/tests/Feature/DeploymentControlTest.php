<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Deployment control panel coverage: the plain `php artisan migrate` action and
 * the editable backend hosting URLs (APP_URL, CORS and Sanctum domains).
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

    public function test_plain_migrate_action_runs_without_the_force_flag(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/v1/admin/deployment-actions/migrate-plain', [
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk();

        $this->assertSame('php artisan migrate', $response->json('data.command'));
        $this->assertTrue($response->json('success'));
    }

    public function test_plain_migrate_is_refused_in_production_with_a_clear_message(): void
    {
        $this->app['env'] = 'production';
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/v1/admin/deployment-actions/migrate-plain', [
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertStatus(422);

        $this->assertStringContainsString('--force', $response->json('message'));
    }

    public function test_forced_migrate_action_is_still_available(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->postJson('/api/v1/admin/deployment-actions/migrate', [
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk();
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
