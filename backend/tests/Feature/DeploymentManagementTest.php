<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeploymentOperation;
use App\Models\Permission;
use App\Models\Reservation;
use App\Models\ReservationCategory;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Deployment management: the database-backed visibility switch, its backend
 * enforcement, the migration modes and the approved-seeder allowlist.
 */
class DeploymentManagementTest extends TestCase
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

    public function test_deployment_pages_and_api_answer_404_while_disabled(): void
    {
        $this->enable(false);
        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/admin/deployment/status')->assertNotFound();
        $this->getJson('/api/v1/admin/deployment/operations')->assertNotFound();
        $this->postJson('/api/v1/admin/deployment/migrate', ['mode' => 'normal', 'confirmation' => 'RUN MIGRATIONS'])->assertNotFound();
        $this->postJson('/api/v1/admin/deployment/seed', ['seeder' => 'roles', 'confirmation' => 'RUN SEEDER'])->assertNotFound();
        $this->getJson('/api/v1/admin/deployment-settings')->assertNotFound();
        $this->postJson('/api/v1/admin/deployment-actions/optimize-clear', ['confirmation' => 'CLEAR CACHES'])->assertNotFound();
    }

    public function test_the_visibility_switch_stays_reachable_while_the_feature_is_off(): void
    {
        $this->enable(false);
        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/admin/deployment-management')
            ->assertOk()
            ->assertJsonPath('data.enabled', false);
    }

    public function test_an_administrator_can_enable_then_disable_and_re_enable(): void
    {
        $this->enable(false);
        Sanctum::actingAs($this->superAdmin());

        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.enabled', true);
        $this->getJson('/api/v1/admin/deployment/status')->assertOk();

        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false);
        $this->getJson('/api/v1/admin/deployment/status')->assertNotFound();

        // Disabling must never remove the ability to switch it back on.
        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => true])->assertOk();
        $this->getJson('/api/v1/admin/deployment/status')->assertOk();
    }

    public function test_the_setting_is_persisted_in_the_database_and_survives_a_cache_rebuild(): void
    {
        Sanctum::actingAs($this->superAdmin());
        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => true])->assertOk();

        $this->assertSame('true', RestaurantSetting::getValue(DeploymentService::SETTING_ENABLED));

        Cache::flush();

        $this->getJson('/api/v1/admin/deployment/status')->assertOk();
        $this->assertSame('true', RestaurantSetting::getValue(DeploymentService::SETTING_ENABLED));
    }

    public function test_guests_customers_and_ordinary_staff_cannot_manage_deployment(): void
    {
        $this->enable(true);

        $this->getJson('/api/v1/admin/deployment/status')->assertUnauthorized();

        $customer = Customer::create([
            'name' => 'Deployment Customer',
            'email' => 'deployment-customer@example.test',
            'phone' => '+233200000321',
            'password' => 'correct-horse-2026',
            'is_active' => true,
        ]);
        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/admin/deployment/status')->assertForbidden();

        $waiter = User::factory()->create(['is_active' => true]);
        $role = Role::create(['name' => 'Deployment Waiter', 'slug' => 'deployment-waiter']);
        $role->permissions()->sync(Permission::firstOrCreate(['slug' => 'reservations.view'], ['name' => 'View Reservations'])->id);
        $waiter->roles()->attach($role);
        Sanctum::actingAs($waiter);

        $this->getJson('/api/v1/admin/deployment/status')->assertForbidden();
        $this->getJson('/api/v1/admin/deployment-management')->assertForbidden();
        $this->putJson('/api/v1/admin/deployment-management', ['enabled' => false])->assertForbidden();
    }

    public function test_migration_status_reads_pending_migrations_from_the_repository(): void
    {
        $service = app(DeploymentService::class);
        $before = $service->migrations();

        $probe = database_path('migrations/9999_99_99_999999_qa_pending_probe.php');
        file_put_contents($probe, "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n    public function down(): void {}\n};\n");

        try {
            $after = $service->migrations();
            $this->assertContains('9999_99_99_999999_qa_pending_probe', $after['pending']);
            $this->assertSame($before['pending_count'] + 1, $after['pending_count']);
        } finally {
            @unlink($probe);
        }
    }

    public function test_normal_migration_mode_reports_a_result_and_preserves_data(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());
        $this->seedReservation();

        $response = $this->postJson('/api/v1/admin/deployment/migrate', [
            'mode' => 'normal',
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk();

        $response->assertJsonPath('data.mode', 'normal');
        $this->assertIsArray($response->json('data.applied'));
        $this->assertIsArray($response->json('data.remaining'));
        $this->assertSame(1, Reservation::count());
        $this->assertGreaterThan(0, \DB::table('migrations')->count());
    }

    public function test_force_migration_mode_is_not_destructive(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());
        $this->seedReservation();

        $response = $this->postJson('/api/v1/admin/deployment/migrate', [
            'mode' => 'force',
            'confirmation' => 'RUN MIGRATIONS',
        ])->assertOk();

        $response->assertJsonPath('data.mode', 'force');
        $this->assertStringNotContainsStringIgnoringCase('migrate:fresh', $response->json('data.output'));
        $this->assertStringNotContainsStringIgnoringCase('wipe', $response->json('data.output'));
        $this->assertStringNotContainsStringIgnoringCase('refresh', $response->json('data.output'));
        $this->assertSame(1, Reservation::count());
    }

    public function test_only_approved_seeders_can_run(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/admin/deployment/seed', [
            'seeder' => 'Database\\Seeders\\DatabaseSeeder',
            'confirmation' => 'RUN SEEDER',
        ])->assertStatus(422);

        $this->postJson('/api/v1/admin/deployment/seed', [
            'seeder' => 'roles',
            'confirmation' => 'RUN SEEDER',
        ])->assertOk()->assertJsonPath('data.seeder', 'roles');
    }

    public function test_approved_seeders_are_idempotent(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/admin/deployment/seed', ['seeder' => 'roles', 'confirmation' => 'RUN SEEDER'])->assertOk();
        $roles = Role::count();
        $permissions = Permission::count();

        $this->postJson('/api/v1/admin/deployment/seed', ['seeder' => 'roles', 'confirmation' => 'RUN SEEDER'])->assertOk();

        $this->assertSame($roles, Role::count());
        $this->assertSame($permissions, Permission::count());
    }

    public function test_two_deployment_operations_cannot_overlap(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());

        $lock = Cache::lock(DeploymentService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());

        try {
            $this->postJson('/api/v1/admin/deployment/migrate', [
                'mode' => 'normal',
                'confirmation' => 'RUN MIGRATIONS',
            ])->assertStatus(409);
        } finally {
            $lock->release();
        }
    }

    public function test_every_deployment_operation_is_recorded(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/admin/deployment/seed', ['seeder' => 'roles', 'confirmation' => 'RUN SEEDER'])->assertOk();

        $operation = DeploymentOperation::query()->where('action', 'seed:roles')->latest('id')->first();
        $this->assertNotNull($operation);
        $this->assertSame(DeploymentOperation::STATUS_SUCCESS, $operation->status);
        $this->assertSame(DeploymentOperation::ACTOR_USER, $operation->actor_type);
        $this->assertSame(app()->environment(), $operation->environment);
    }

    public function test_the_old_migrate_action_is_gone(): void
    {
        $this->enable(true);
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/admin/deployment-actions/migrate', ['confirmation' => 'RUN MIGRATIONS'])->assertNotFound();
        $this->postJson('/api/v1/admin/deployment-actions/seed', ['confirmation' => 'RUN ALL SEEDERS'])->assertNotFound();
    }

    private function seedReservation(): void
    {
        $category = ReservationCategory::create([
            'code' => ReservationCategory::CODE_TABLE,
            'name' => 'Table reservation',
            'pricing_mode' => ReservationCategory::PRICING_QUOTE,
            'is_active' => true,
        ]);

        Reservation::create([
            'reference' => 'RSV-DEPLOY-1',
            'reservation_category_id' => $category->id,
            'resource_mode' => Reservation::MODE_TABLE,
            'status' => Reservation::STATUS_PENDING,
            'party_size' => 2,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'contact_name' => 'Deployment Guest',
            'contact_phone' => '+233200000555',
        ]);
    }
}
