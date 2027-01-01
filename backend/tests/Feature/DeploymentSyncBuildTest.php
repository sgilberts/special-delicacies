<?php

namespace Tests\Feature;

use App\Models\DeploymentEnvironment;
use App\Models\DeploymentGitHubSetting;
use App\Models\DeploymentOperation;
use App\Models\RestaurantSetting;
use App\Models\Role;
use App\Models\TwoFactorSetting;
use App\Models\User;
use App\Services\Deployment\Agents\AgentFactory;
use App\Services\Deployment\ApprovedOperations;
use App\Services\DeploymentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The GitHub Sync & Build Manager: authorisation, the visibility switch, the
 * write-only credentials, the confirmation phrases, the deployment lock and a
 * real fast-forward synchronisation.
 *
 * The environment under test is a throw-away git repository created in the
 * system temp directory with a bare remote, so a synchronisation here is the
 * genuine article — fetch, commit range, fast-forward merge — without reaching
 * GitHub or depending on where this checkout lives.
 */
class DeploymentSyncBuildTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $staff;

    /** Root of the throw-away repository fixture. */
    private string $fixture = '';

    /** The bare remote the environment synchronises from. */
    private string $remoteDir = '';

    /** The environment's working copy. */
    private string $projectDir = '';

    /** A developer clone that pushes new commits to the remote. */
    private string $developerDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        $this->makeRepository();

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

        // The panel must not pick up a real credential from the server
        // environment: every test here works against the local fixture remote.
        config(['services.github.token' => null]);
        DeploymentGitHubSetting::current()->forceFill([
            'repository_owner' => 'sgilberts',
            'repository_name' => 'special-delicacies',
            'repository_url' => 'file://'.$this->remoteDir,
            'branch' => 'main',
            'auth_method' => DeploymentGitHubSetting::AUTH_TOKEN,
            'token' => null,
        ])->save();
    }

    protected function tearDown(): void
    {
        if ($this->fixture !== '' && is_dir($this->fixture)) {
            $this->deleteDirectory($this->fixture);
        }

        parent::tearDown();
    }

    private function environment(array $overrides = []): DeploymentEnvironment
    {
        return DeploymentEnvironment::create(array_merge([
            'name' => 'Local test',
            'type' => DeploymentEnvironment::TYPE_LOCAL_OTHER,
            'agent_mode' => DeploymentEnvironment::AGENT_LOCAL,
            'project_dir' => $this->projectDir,
            'repository_url' => 'file://'.$this->remoteDir,
            'frontend_dir' => 'frontend',
            'backend_dir' => 'backend',
            'branch' => 'main',
            'is_active' => true,
        ], $overrides));
    }

    /** A bare remote, a developer clone and the environment's working copy. */
    private function makeRepository(): void
    {
        $this->fixture = sys_get_temp_dir().'/deploy-suite-'.bin2hex(random_bytes(4));
        mkdir($this->fixture, 0777, true);

        $this->remoteDir = $this->fixture.'/remote.git';
        $this->developerDir = $this->fixture.'/developer';
        $this->projectDir = $this->fixture.'/project';

        $this->git($this->fixture, ['init', '--bare', '--initial-branch=main', $this->remoteDir]);
        $this->git($this->fixture, ['clone', $this->remoteDir, $this->developerDir]);
        $this->writeFile($this->developerDir.'/README.md', "# Special Delicacies\n");
        $this->writeFile($this->developerDir.'/frontend/package.json', "{\"name\":\"fixture\",\"version\":\"1.0.0\",\"scripts\":{\"build\":\"node build.mjs\"}}\n");
        $this->writeFile($this->developerDir.'/frontend/package-lock.json', "{\"name\":\"fixture\",\"version\":\"1.0.0\",\"lockfileVersion\":3,\"requires\":true,\"packages\":{\"\":{\"name\":\"fixture\",\"version\":\"1.0.0\"}}}\n");
        $this->writeFile($this->developerDir.'/frontend/build.mjs', "import fs from 'node:fs';\nfs.mkdirSync('dist', { recursive: true });\nfs.writeFileSync('dist/index.html', 'built');\n");
        $this->writeFile($this->developerDir.'/backend/composer.json', "{}\n");
        $this->commit($this->developerDir, 'Initial commit');
        $this->git($this->developerDir, ['push', 'origin', 'HEAD:refs/heads/main']);

        $this->git($this->fixture, ['clone', $this->remoteDir, $this->projectDir]);
        // The deployment commit service must use this repository identity,
        // never silently replace it with the logged-in application's user.
        $this->git($this->projectDir, ['config', 'user.name', 'Deployment suite']);
        $this->git($this->projectDir, ['config', 'user.email', 'suite@special-delicacies.test']);
    }

    /** Commit in the developer clone and push it, returning the new commit sha. */
    private function pushCommit(string $message, array $files = []): string
    {
        foreach ($files as $path => $contents) {
            $this->writeFile($this->developerDir.'/'.$path, $contents);
        }
        $this->git($this->developerDir, ['add', '--all']);
        $this->commit($this->developerDir, $message);
        $this->git($this->developerDir, ['push', 'origin', 'HEAD:refs/heads/main']);

        return $this->headOf($this->developerDir);
    }

    private function headOf(string $directory): string
    {
        return $this->git($directory, ['rev-parse', 'HEAD']);
    }

    private function writeFile(string $path, string $contents): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($path, $contents);
    }

    private function commit(string $directory, string $message): void
    {
        $this->git($directory, ['add', '--all']);
        $this->git($directory, [
            '-c', 'user.email=suite@special-delicacies.test',
            '-c', 'user.name=Deployment suite',
            'commit', '--no-gpg-sign', '-m', $message,
        ]);
    }

    /** @param list<string> $arguments */
    private function git(string $directory, array $arguments): string
    {
        $process = new Process(['git', ...$arguments], $directory);
        $process->mustRun();

        return trim($process->getOutput());
    }

    private function deleteDirectory(string $directory): void
    {
        $items = @scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory.'/'.$item;
            is_dir($path) && ! is_link($path) ? $this->deleteDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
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

    public function test_the_lock_is_taken_before_the_environment_is_probed(): void
    {
        Sanctum::actingAs($this->superAdmin);

        // A project directory that does not exist: without the early lock the
        // probe would answer 422 (unreachable) instead of refusing the run, and
        // a second operation could slip in while the first one was reading.
        $environment = $this->environment(['project_dir' => $this->fixture.'/missing']);
        $lock = app(DeploymentService::class)->acquireLock();

        try {
            $this->postJson('/api/v1/admin/deployment-runs/sync', [
                'environment_id' => $environment->id,
                'confirmation' => 'SYNCHRONISE',
            ])->assertStatus(409)->assertJsonPath('success', false);

            $this->postJson('/api/v1/admin/deployment-runs/build', [
                'environment_id' => $environment->id,
                'scope' => 'frontend',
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

    public function test_frontend_build_runs_npm_ci_and_verifies_real_production_output_through_the_api(): void
    {
        Sanctum::actingAs($this->superAdmin);
        $environment = $this->environment();

        $response = $this->postJson('/api/v1/admin/deployment-runs/build', [
            'environment_id' => $environment->id,
            'scope' => 'frontend',
            'confirmation' => 'BUILD APPLICATION',
        ])->assertOk()->assertJsonPath('success', true);

        $response->assertJsonPath('data.report.package_manager', 'npm');
        $response->assertJsonPath('data.report.assets.verified', true);
        $this->assertFileExists($this->projectDir.'/frontend/dist/index.html');
        $this->assertStringContainsString('built', (string) file_get_contents($this->projectDir.'/frontend/dist/index.html'));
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

    public function test_a_connection_test_without_a_credential_reports_the_configuration_gap(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->environment();

        $response = $this->postJson('/api/v1/admin/deployment-github/test')->assertOk();

        $response->assertJsonPath('data.ok', true);
        $response->assertJsonPath('data.source', 'git');
        $this->assertStringContainsString('No token is configured', (string) $response->json('data.message'));
        $this->assertSame($this->headOf($this->remoteDir), $response->json('data.commit.sha'));
    }

    public function test_a_connection_test_without_a_token_or_environment_checks_a_public_github_repo_via_api(): void
    {
        Sanctum::actingAs($this->superAdmin);

        DeploymentGitHubSetting::current()->forceFill([
            'repository_owner' => 'sgilberts',
            'repository_name' => 'special-delicacies',
            'repository_url' => 'https://github.com/sgilberts/special-delicacies.git',
            'branch' => 'main',
            'auth_method' => DeploymentGitHubSetting::AUTH_NONE,
            'token' => null,
        ])->save();

        Http::fake([
            'https://api.github.com/repos/sgilberts/special-delicacies' => Http::response([
                'full_name' => 'sgilberts/special-delicacies',
                'private' => false,
                'default_branch' => 'main',
                'html_url' => 'https://github.com/sgilberts/special-delicacies',
            ]),
            'https://api.github.com/repos/sgilberts/special-delicacies/branches/main' => Http::response([
                'commit' => [
                    'sha' => '1234567890abcdef1234567890abcdef12345678',
                    'html_url' => 'https://github.com/sgilberts/special-delicacies/commit/1234567890abcdef1234567890abcdef12345678',
                    'commit' => [
                        'message' => 'Public commit message',
                        'author' => ['name' => 'Tester', 'date' => '2026-12-31T00:00:00Z'],
                    ],
                ],
            ]),
        ]);

        $response = $this->postJson('/api/v1/admin/deployment-github/test')->assertOk();

        $response->assertJsonPath('data.ok', true);
        $response->assertJsonPath('data.source', 'api');
        $response->assertJsonPath('data.commit.sha', '1234567890abcdef1234567890abcdef12345678');
        $this->assertStringContainsString('public read-only access', (string) $response->json('data.message'));
    }

    public function test_the_repository_status_reports_the_commits_and_files_waiting_on_the_remote(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $deployed = $this->headOf($this->projectDir);
        $remote = $this->pushCommit('Add the delivery note', [
            'docs/delivery.md' => "# Delivery\n",
            'frontend/src/App.tsx' => "export default function App() { return null; }\n",
        ]);

        $response = $this->getJson('/api/v1/admin/deployment-github/status?environment_id='.$environment->id.'&refresh=1')->assertOk();

        $response->assertJsonPath('data.deployed.commit', $deployed);
        $response->assertJsonPath('data.remote.commit', $remote);
        $response->assertJsonPath('data.updates.available', true);
        $response->assertJsonPath('data.updates.ahead_by', 1);
        $response->assertJsonPath('data.connection.ok', true);

        $files = array_column($response->json('data.updates.files'), 'filename');
        sort($files);
        $this->assertSame(['docs/delivery.md', 'frontend/src/App.tsx'], $files);
        $this->assertSame('Add the delivery note', $response->json('data.updates.commits.0.message'));
    }

    public function test_a_confirmed_synchronisation_fast_forwards_the_environment_to_the_new_commit(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $before = $this->headOf($this->projectDir);
        $remote = $this->pushCommit('Add the delivery note', ['docs/delivery.md' => "# Delivery\n"]);

        $response = $this->postJson('/api/v1/admin/deployment-runs/sync', [
            'environment_id' => $environment->id,
            'confirmation' => 'SYNCHRONISE',
        ])->assertOk()->assertJsonPath('success', true);

        $response->assertJsonPath('data.new_commit', $remote);
        $response->assertJsonPath('data.previous_commit', $before);
        $response->assertJsonPath('data.code', 'synchronised');

        // The working copy really moved, and the environment recorded it.
        $this->assertSame($remote, $this->headOf($this->projectDir));
        $this->assertSame($remote, $environment->fresh()->deployed_commit);
        $this->assertFileExists($this->projectDir.'/docs/delivery.md');

        // The run is in the history with both commits and the actor.
        $history = $this->getJson('/api/v1/admin/deployment-runs/history')->assertOk()->json('data');
        $this->assertSame('github.sync', $history[0]['action']);
        $this->assertSame('success', $history[0]['status']);
        $this->assertSame($before, $history[0]['previous_commit']);
        $this->assertSame($remote, $history[0]['new_commit']);
        $this->assertSame($this->superAdmin->email, $history[0]['actor']);
        $this->assertNotNull($history[0]['duration_ms']);
    }

    public function test_an_environment_already_on_the_latest_commit_reports_it_without_changing_anything(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $head = $this->headOf($this->projectDir);

        $this->postJson('/api/v1/admin/deployment-runs/sync', [
            'environment_id' => $environment->id,
            'confirmation' => 'SYNCHRONISE',
        ])->assertOk()
            ->assertJsonPath('data.code', 'already_current')
            ->assertJsonPath('data.new_commit', $head);

        $this->assertSame($head, $this->headOf($this->projectDir));
    }

    public function test_uncommitted_local_changes_stop_a_synchronisation_before_anything_is_applied(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $before = $this->headOf($this->projectDir);
        $this->writeFile($this->projectDir.'/README.md', "# Special Delicacies\n\nLocal edit that must survive.\n");
        $remote = $this->pushCommit('Add the delivery note', ['docs/delivery.md' => "# Delivery\n"]);

        $response = $this->postJson('/api/v1/admin/deployment-runs/sync', [
            'environment_id' => $environment->id,
            'confirmation' => 'SYNCHRONISE',
        ])->assertStatus(409)->assertJsonPath('success', false);

        $response->assertJsonPath('data.code', 'local_changes');
        $this->assertContains('README.md', $response->json('data.dirty_files'));

        // Nothing was applied: the commit and the local edit are both intact.
        $this->assertSame($before, $this->headOf($this->projectDir));
        $this->assertStringContainsString('Local edit that must survive.', (string) file_get_contents($this->projectDir.'/README.md'));
        $this->assertNotSame($remote, $this->headOf($this->projectDir));
    }

    public function test_a_snapshot_keeps_the_local_changes_before_they_are_replaced(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $this->writeFile($this->projectDir.'/README.md', "# Special Delicacies\n\nLocal edit that must survive.\n");
        $remote = $this->pushCommit('Add the delivery note', ['docs/delivery.md' => "# Delivery\n"]);

        $response = $this->postJson('/api/v1/admin/deployment-runs/sync', [
            'environment_id' => $environment->id,
            'confirmation' => 'SYNCHRONISE WITH SNAPSHOT',
            'allow_snapshot' => true,
        ])->assertOk()->assertJsonPath('success', true);

        $response->assertJsonPath('data.new_commit', $remote);
        $response->assertJsonPath('data.stashed', true);
        $this->assertSame($remote, $this->headOf($this->projectDir));

        // The edit is recoverable from the stash the run created.
        $this->assertStringContainsString(
            'Local edit that must survive.',
            $this->git($this->projectDir, ['stash', 'show', '-p']),
        );
    }

    public function test_frontend_inspect_works_via_php_without_requiring_node(): void
    {
        $environment = $this->environment();
        $result = app(AgentFactory::class)
            ->for($environment)
            ->run($environment, ApprovedOperations::FRONTEND_INSPECT);

        $this->assertTrue($result->ok, $result->error);
        $this->assertArrayHasKey('scripts', $result->data);
        $this->assertArrayHasKey('build', $result->data['scripts']);
    }

    public function test_commit_and_push_commits_safe_files_skips_secrets_and_pushes_to_remote(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $before = $this->headOf($this->remoteDir);

        $this->writeFile($this->projectDir.'/docs/pushed-from-panel.md', "# Pushed\n");
        $this->writeFile($this->projectDir.'/sd-bck.env', "DB_PASSWORD=should-never-be-pushed\n");
        $this->writeFile($this->projectDir.'/.DS_Store', 'macos');

        $response = $this->postJson('/api/v1/admin/deployment-runs/push', [
            'environment_id' => $environment->id,
            'message' => 'Push docs update from panel',
            'confirmation' => 'COMMIT AND PUSH',
        ]);
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $response->assertJsonPath('success', true);

        $newCommit = (string) $response->json('data.new_commit');
        $this->assertNotSame($before, $newCommit);
        $this->assertSame($newCommit, $this->headOf($this->remoteDir));
        $this->assertContains('docs/pushed-from-panel.md', $response->json('data.committed_files'));
        $this->assertContains('sd-bck.env', $response->json('data.skipped_files'));
        $this->assertContains('.DS_Store', $response->json('data.skipped_files'));

        $remoteTree = $this->git($this->remoteDir, ['ls-tree', '-r', '--name-only', 'main']);
        $this->assertStringContainsString('docs/pushed-from-panel.md', $remoteTree);
        $this->assertStringNotContainsString('sd-bck.env', $remoteTree);
        $this->assertStringNotContainsString('.DS_Store', $remoteTree);

        $history = $this->getJson('/api/v1/admin/deployment-runs/history')->assertOk()->json('data');
        $this->assertSame('github.push', $history[0]['action']);
        $this->assertSame('success', $history[0]['status']);
    }

    public function test_commit_refuses_to_invent_a_git_author_identity(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $before = $this->headOf($this->remoteDir);
        // Empty local values override any developer-wide identity without
        // assuming what is installed in the test runner's global Git config.
        $this->git($this->projectDir, ['config', 'user.name', '']);
        $this->git($this->projectDir, ['config', 'user.email', '']);
        $this->writeFile($this->projectDir.'/docs/identity-check.md', "# Identity check\n");

        $response = $this->postJson('/api/v1/admin/deployment-runs/push', [
            'environment_id' => $environment->id,
            'message' => 'Check configured git identity',
            'confirmation' => 'COMMIT AND PUSH',
        ]);
        $this->assertSame(422, $response->status(), (string) $response->getContent());

        $response->assertJsonPath('data.code', 'git_identity_missing');
        $this->assertSame($before, $this->headOf($this->remoteDir));
        $this->assertFileExists($this->projectDir.'/docs/identity-check.md');
    }

    public function test_repository_status_preserves_unstaged_staged_and_untracked_kinds(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $environment = $this->environment();
        $this->writeFile($this->projectDir.'/README.md', "# Modified\n");
        $this->writeFile($this->projectDir.'/docs/staged.md', "# Staged\n");
        $this->writeFile($this->projectDir.'/docs/untracked.md', "# Untracked\n");
        $this->git($this->projectDir, ['add', '--', 'docs/staged.md']);

        $response = $this->getJson('/api/v1/admin/deployment-github/status?environment_id='.$environment->id.'&refresh=1')->assertOk();
        $changes = collect($response->json('data.deployed.changes'))->keyBy('path');

        $this->assertSame('unstaged', $changes['README.md']['kind'] ?? null);
        $this->assertSame('staged', $changes['docs/staged.md']['kind'] ?? null);
        $this->assertSame('untracked', $changes['docs/untracked.md']['kind'] ?? null);
    }

    public function test_push_requires_super_admin_and_confirmation_phrase(): void
    {
        $environment = $this->environment();

        Sanctum::actingAs($this->staff);
        $this->postJson('/api/v1/admin/deployment-runs/push', [
            'environment_id' => $environment->id,
            'message' => 'Test push',
            'confirmation' => 'COMMIT AND PUSH',
        ])->assertForbidden();

        Sanctum::actingAs($this->superAdmin);
        $this->postJson('/api/v1/admin/deployment-runs/push', [
            'environment_id' => $environment->id,
            'message' => 'Test push',
            'confirmation' => 'wrong',
        ])->assertStatus(422);
    }
}
