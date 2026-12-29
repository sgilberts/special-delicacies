<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeploymentOperation;
use App\Models\Permission;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Deployment Settings on the public website: the default-enabled switch, the
 * two public reads (availability and overview), their 404 behaviour while the
 * feature is off, and the Super Administrator-only operations behind them.
 */
class PublicDeploymentTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin']);
        $role->permissions()->sync(Permission::query()->pluck('id'));
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function enable(bool $enabled = true): void
    {
        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, $enabled ? 'true' : 'false', 'deployment');
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_29_000003_default_deployment_management_enabled.php');
    }

    public function test_management_is_enabled_when_the_setting_has_never_been_written(): void
    {
        RestaurantSetting::where('key', DeploymentService::SETTING_ENABLED)->delete();

        $this->assertTrue(app(DeploymentService::class)->managementEnabled());
        $this->getJson('/api/v1/deployment/availability')
            ->assertOk()
            ->assertJsonPath('data.enabled', true);
    }

    public function test_a_null_or_empty_setting_still_means_enabled(): void
    {
        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, null, 'deployment');
        $this->assertTrue(app(DeploymentService::class)->managementEnabled());

        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, '', 'deployment');
        $this->assertTrue(app(DeploymentService::class)->managementEnabled());
    }

    public function test_an_explicitly_disabled_setting_stays_disabled(): void
    {
        $this->enable(false);

        $this->assertFalse(app(DeploymentService::class)->managementEnabled());
        $this->getJson('/api/v1/deployment/availability')
            ->assertOk()
            ->assertJsonPath('data.enabled', false);
    }

    public function test_the_default_migration_initialises_a_missing_setting_without_overwriting_a_choice(): void
    {
        RestaurantSetting::where('key', DeploymentService::SETTING_ENABLED)->delete();
        $this->migration()->up();
        $this->assertSame('true', RestaurantSetting::getValue(DeploymentService::SETTING_ENABLED));

        // An administrator's explicit choice survives a later run.
        $this->enable(false);
        $this->migration()->up();
        $this->assertSame('false', RestaurantSetting::getValue(DeploymentService::SETTING_ENABLED));
    }

    public function test_a_guest_can_read_the_public_overview_while_enabled(): void
    {
        $this->enable(true);

        $this->getJson('/api/v1/deployment/overview')
            ->assertOk()
            ->assertJsonPath('data.management_enabled', true)
            ->assertJsonStructure(['data' => [
                'initialized',
                'initialized_at',
                'environment',
                'database' => ['connected', 'driver'],
                'migrations' => ['applied_count', 'pending_count'],
                'seeders' => [['key', 'label', 'group', 'description']],
                'operations',
                'health' => ['backend', 'database', 'reverb', 'storage'],
            ]]);
    }

    public function test_the_public_overview_never_returns_an_actor_identity_or_a_credential(): void
    {
        $this->enable(true);
        DeploymentOperation::create([
            'action' => 'migrate',
            'status' => DeploymentOperation::STATUS_SUCCESS,
            'actor_type' => DeploymentOperation::ACTOR_USER,
            'actor_label' => 'secret-admin@example.test',
            'environment' => 'testing',
            'summary' => 'Migration run',
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/deployment/overview')->assertOk();

        $response->assertJsonMissingPath('data.operations.0.actor');
        $this->assertStringNotContainsString('secret-admin@example.test', (string) $response->getContent());
        $this->assertStringNotContainsString('APP_KEY', (string) $response->getContent());
        $this->assertStringNotContainsString('DB_PASSWORD', (string) $response->getContent());
    }

    public function test_the_public_overview_answers_404_while_disabled(): void
    {
        $this->enable(false);

        $this->getJson('/api/v1/deployment/overview')->assertNotFound();
    }

    public function test_only_a_super_administrator_can_change_availability(): void
    {
        $this->enable(true);

        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => false])->assertUnauthorized();

        $customer = Customer::create([
            'name' => 'Public Deployment Customer',
            'email' => 'public-deployment-customer@example.test',
            'phone' => '+233200000322',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
        Sanctum::actingAs($customer);
        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => false])->assertForbidden();

        $staff = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'Deployment Viewer', 'slug' => 'deployment-viewer']);
        $role->permissions()->sync(Permission::firstOrCreate(['slug' => 'reservations.view'], ['name' => 'View Reservations'])->id);
        $staff->roles()->attach($role);
        Sanctum::actingAs($staff);
        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => false])->assertForbidden();

        Sanctum::actingAs($this->superAdmin());
        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false);
        $this->getJson('/api/v1/deployment/overview')->assertNotFound();
        $this->getJson('/api/v1/deployment/availability')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_guests_cannot_run_public_page_operations(): void
    {
        $this->enable(true);

        $this->postJson('/api/v1/admin/deployment/migrate', ['mode' => 'normal', 'confirmation' => 'RUN MIGRATIONS'])->assertUnauthorized();
        $this->postJson('/api/v1/admin/deployment/seed', ['seeder' => 'roles', 'confirmation' => 'RUN SEEDER'])->assertUnauthorized();
        $this->postJson('/api/v1/admin/deployment-actions/optimize', ['confirmation' => 'OPTIMISE APPLICATION'])->assertUnauthorized();
        $this->postJson('/api/v1/admin/deployment-actions/optimize-clear', ['confirmation' => 'CLEAR CACHES'])->assertUnauthorized();
        $this->postJson('/api/v1/admin/deployment-actions/storage-link', ['confirmation' => 'CREATE STORAGE LINK'])->assertUnauthorized();
        $this->putJson('/api/v1/admin/deployment-settings', [])->assertUnauthorized();
    }

    public function test_maintenance_actions_require_a_super_administrator_and_their_confirmation(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());

        // A wrong confirmation is refused before any command runs. The test
        // deliberately stops there: `optimize` writes cached config, route and
        // view files into the checkout, which a test run must not do.
        $this->postJson('/api/v1/admin/deployment-actions/optimize', ['confirmation' => 'wrong'])
            ->assertStatus(422);
        $this->postJson('/api/v1/admin/deployment-actions/optimize-clear', ['confirmation' => 'wrong'])
            ->assertStatus(422);
        $this->postJson('/api/v1/admin/deployment-actions/storage-link', ['confirmation' => 'wrong'])
            ->assertStatus(422);
        $this->postJson('/api/v1/admin/deployment-actions/not-an-action', ['confirmation' => 'wrong'])
            ->assertNotFound();
    }
}
