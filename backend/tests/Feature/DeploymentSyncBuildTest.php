<?php

namespace Tests\Feature;

use App\Models\DeploymentEnvironment;
use App\Models\DeploymentGitHubSetting;
use App\Models\DeploymentOperation;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\TwoFactorSetting;
use App\Models\User;
use App\Services\DeploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The GitHub Sync & Build Manager: authorisation, the visibility switch, the
 * write-only credentials, the confirmation phrases and the deployment lock.
 *
 * The operations themselves need a real environment and are exercised against
 * one outside the suite; here every route is proven to refuse the requests it
 * must never accept.
 */
class DeploymentSyncBuildTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);

        $this->superAdmin = User::factory()->create(['is_active' => true]);
        $this->superAdmin->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());

        $this->staff = User::factory()->create(['is_active' => true]);
        $this->staff->roles()->attach(Role::where('slug', 'admin')->firstOrFail());

        // Both accounts have completed authenticator enrollment, so a refusal
        // below can only come from the super-administrator role check and not
        // from the enrollment gate that runs before it.
        foreach ([$this->superAdmin, $this->staff] as $account) {
            TwoFactorSetting::updateOrCreate(
                ['authenticatable_type' => User::class, 'authenticatable_id' => $account->id],
                ['secret' => bin2hex(random_bytes(10)), 'confirmed_at' => now()],
            );
        }

        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'true', 'deployment');
    }

    private function environment(array $overrides = []): DeploymentEnvironment
    {
        return DeploymentEnvironment::create(array_merge([
            'name' => 'Local test',
            'type' => DeploymentEnvironment::TYPE_LOCAL_OTHER,
            'agent_mode' => DeploymentEnvironment::AGENT_LOCAL,
            'project_dir' => base_path(),
            'frontend_dir' => 'frontend',
            'backend_dir' => 'backend',
            'branch' => 'main',
            'is_active' => true,
        ], $overrides));
    }

    private function operation(string $action, string $status = DeploymentOperation::STATUS_SUCCESS): DeploymentOperation
    {
        return DeploymentOperation::create([
            'action' => $action,
            'status' => $status,
            'actor_type' => DeploymentOperation::ACTOR_USER,
            'environment' => 'testing',
            'summary' => 'Recorded for the suite.',
            'output' => '',
            'started_at' => now(),
            'finished_at' => now(),
            'duration_ms' => 12,
        ]);
    }

    public function test_every_sync_and_build_endpoint_refuses_a_non_super_administrator(): void
    {
        Sanctum::actingAs($this->staff);

        $environment = $this->environment();
        $operation = $this->operation('github.sync');

        $this->getJson('/api/v1/admin/deployment-github')->assertForbidden();
        $this->putJson('/api/v1/admin/deployment-github', [])->assertForbidden();
        $this->postJson('/api/v1/admin/deployment-github/test')->assertForbidden();
        $this->getJson('/api/v1/admin/deployment-github/status?environment_id='.$environment->id)->assertForbidden();
        $this->getJson('/api/v1/admin/deployment-environments')->assertForbidden();
        $this->postJson('/api/v1/admin/deployment-environments', [])->assertForbidden();
        $this->putJson('/api/v1/admin/deployment-environments/'.$environment->id, [])->assertForbidden();
        $this->deleteJson('/api/v1/admin/deployment-environments/'.$environment->id)->assertForbidden();
        $this->postJson('/api/v1/admin/deployment-environments/'.$environment->id.'/test')->assertForbidden();
        $this->getJson('/api/v1/admin/deployment-runs/history')->assertForbidden();
        $this->getJson('/api/v1/admin/deployment-runs/'.$operation->id)->assertForbidden();
    }

    public function test_sync_and_build_endpoints_refuse_a_non_super_administrator(): void
    {
        Sanctum::actingAs($this->staff);

        $environment = $this->environment();

        foreach (['sync', 'build'] as $action) {
            $this->postJson('/api/v1/admin/deployment-runs/'.$action, [
                'environment_id' => $environment->id,
                'scope' => 'full',
                'confirmation' => $action === 'sync' ? 'SYNCHRONISE' : 'BUILD APPLICATION',
            ])->assertForbidden();

            $this->postJson('/api/v1/admin/deployment-runs/'.$action.'/stream', [
                'environment_id' => $environment->id,
                'scope' => 'full',
                'confirmation' => $action === 'sync' ? 'SYNCHRONISE' : 'BUILD APPLICATION',
            ])->assertForbidden();
        }
    }

    public function test_every_endpoint_answers_404_while_deployment_management_is_disabled(): void
    {
        RestaurantSetting::setValue(DeploymentService::SETTING_ENABLED, 'false', 'deployment');
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();

        $this->getJson('/api/v1/admin/deployment-github')->assertNotFound();
        $this->getJson('/api/v1/admin/deployment-environments')->assertNotFound();
        $this->postJson('/api/v1/admin/deployment-runs/sync', ['environment_id' => $environment->id])->assertNotFound();
        $this->getJson('/api/v1/admin/deployment-runs/history')->assertNotFound();
    }

    public function test_the_github_token_is_stored_encrypted_and_never_returned(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $payload = [
            'repository_owner' => 'sgilberts',
            'repository_name' => 'special-delicacies',
            'repository_url' => 'https://github.com/sgilberts/special-delicacies.git',
            'branch' => 'main',
            'auth_method' => DeploymentGitHubSetting::AUTH_TOKEN,
        ];

        $response = $this->putJson('/api/v1/admin/deployment-github', $payload + [
            'token' => 'github_pat_suite_only_placeholder_value',
        ])->assertOk();

        $response->assertJsonPath('data.token_configured', true);
        $response->assertJsonPath('data.token_source', 'panel');
        $this->assertArrayNotHasKey('token', $response->json('data'));

        $row = DB::table('deployment_github_settings')->first();
        $this->assertNotSame('github_pat_suite_only_placeholder_value', $row->token);
        $this->assertSame('github_pat_suite_only_placeholder_value', DeploymentGitHubSetting::current()->token);

        // The panel can remove the stored token without touching the repository.
        $this->putJson('/api/v1/admin/deployment-github', $payload + ['clear_token' => true])
            ->assertOk()
            ->assertJsonPath('data.token_configured', false);

        $this->assertNull(DeploymentGitHubSetting::current()->token);
    }

    public function test_environment_secrets_are_write_only(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/v1/admin/deployment-environments', [
            'name' => 'ServBay workstation',
            'type' => DeploymentEnvironment::TYPE_LOCAL_SERVBAY,
            'agent_mode' => DeploymentEnvironment::AGENT_HTTP,
            'endpoint' => 'https://servbay.local:9443',
            'agent_token' => 'suite-agent-secret-value-0123456789',
            'project_dir' => 'C:/ServBay/www/special-delicacies',
            'frontend_dir' => 'frontend',
            'backend_dir' => 'backend',
            'branch' => 'main',
        ])->assertCreated();

        $response->assertJsonPath('data.agent_token_configured', true);
        $this->assertArrayNotHasKey('agent_token', $response->json('data'));

        $environment = DeploymentEnvironment::query()->firstOrFail();
        $this->assertSame('suite-agent-secret-value-0123456789', $environment->agent_token);
        $this->assertNotSame('suite-agent-secret-value-0123456789', DB::table('deployment_environments')->first()->agent_token);
    }

    public function test_an_environment_is_probed_and_its_tools_reported(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();

        $this->postJson('/api/v1/admin/deployment-environments/'.$environment->id.'/test')
            ->assertOk()
            ->assertJsonPath('data.capabilities.worktree', true)
            ->assertJsonPath('data.capabilities.git', true);
    }

    public function test_a_synchronisation_needs_the_confirmation_phrase(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();

        $this->postJson('/api/v1/admin/deployment-runs/sync', [
            'environment_id' => $environment->id,
            'confirmation' => 'yes please',
        ])->assertStatus(422)->assertJsonPath('success', false);

        $this->postJson('/api/v1/admin/deployment-runs/sync', [
            'environment_id' => $environment->id,
            'confirmation' => 'SYNCHRONISE WITH SNAPSHOT',
        ])->assertStatus(422);
    }

    public function test_a_second_operation_is_refused_while_the_deployment_lock_is_held(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $lock = app(DeploymentService::class)->acquireLock();

        try {
            $this->postJson('/api/v1/admin/deployment-runs/sync', [
                'environment_id' => $environment->id,
                'confirmation' => 'SYNCHRONISE',
            ])->assertStatus(409)->assertJsonPath('success', false);

            $this->postJson('/api/v1/admin/deployment-runs/build', [
                'environment_id' => $environment->id,
                'scope' => 'full',
                'confirmation' => 'BUILD APPLICATION',
            ])->assertStatus(409)->assertJsonPath('success', false);
        } finally {
            $lock->release();
        }
    }

    public function test_a_build_scope_must_be_one_of_the_approved_scopes(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();

        $this->postJson('/api/v1/admin/deployment-runs/build', [
            'environment_id' => $environment->id,
            'scope' => 'database',
            'confirmation' => 'BUILD APPLICATION',
        ])->assertStatus(422);
    }

    public function test_the_history_lists_only_synchronisation_and_build_runs(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->operation('github.sync');
        $this->operation('build.full', DeploymentOperation::STATUS_FAILED);
        $this->operation('migrate');

        $response = $this->getJson('/api/v1/admin/deployment-runs/history')->assertOk();

        $actions = array_column($response->json('data'), 'action');
        sort($actions);

        $this->assertSame(['build.full', 'github.sync'], $actions);
    }
}
