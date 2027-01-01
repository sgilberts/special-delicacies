<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeploymentEnvironment;
use App\Services\AuditService;
use App\Services\Deployment\Agents\AgentFactory;
use App\Services\Deployment\ApprovedOperations;
use App\Services\Deployment\DeploymentAccessService;
use App\Services\Deployment\RepositoryStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Register and manage the environments the Sync & Build Manager may operate on.
 *
 * Each environment carries its own directories, branch and transport, because
 * a ServBay machine on Windows, a shared-hosting account and a VPS never share
 * a layout. Secrets (the SSH key and the agent secret) are write-only: the API
 * reports whether one is stored, never the value.
 */
class DeploymentEnvironmentController extends Controller
{
    public function __construct(
        private readonly AgentFactory $agents,
        private readonly RepositoryStatusService $status,
    ) {}

    public function index(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to view deployment environments.');

        $environments = DeploymentEnvironment::query()->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $environments->map(fn (DeploymentEnvironment $environment): array => $this->payload($environment))->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to register deployment environments.');

        $validated = $this->validateEnvironment($request);

        $environment = DeploymentEnvironment::create(array_merge($validated, [
            'created_by' => $request->user()?->getAuthIdentifier(),
        ]));

        app(AuditService::class)->log(
            $request->user(),
            'deployment.environment_created',
            'Deployment environment “'.$environment->name.'” registered.',
            $environment,
            null,
            $environment->only(['name', 'type', 'agent_mode', 'project_dir', 'branch']),
        );

        return response()->json([
            'success' => true,
            'message' => 'Environment registered.',
            'data' => $this->payload($environment->fresh()),
        ], 201);
    }

    public function update(Request $request, DeploymentEnvironment $environment): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to change deployment environments.');

        $validated = $this->validateEnvironment($request, $environment);

        // An empty secret field keeps the stored value instead of erasing it.
        foreach (['ssh_private_key', 'agent_token'] as $secret) {
            if (array_key_exists($secret, $validated) && trim((string) $validated[$secret]) === '') {
                unset($validated[$secret]);
            }
        }

        $previous = $environment->only(['name', 'type', 'agent_mode', 'endpoint', 'project_dir', 'frontend_dir', 'backend_dir', 'branch']);
        $environment->fill($validated)->save();

        app(AuditService::class)->log(
            $request->user(),
            'deployment.environment_updated',
            'Deployment environment “'.$environment->name.'” updated.',
            $environment,
            $previous,
            $environment->only(['name', 'type', 'agent_mode', 'endpoint', 'project_dir', 'frontend_dir', 'backend_dir', 'branch']),
        );

        return response()->json([
            'success' => true,
            'message' => 'Environment updated.',
            'data' => $this->payload($environment->fresh()),
        ]);
    }

    public function destroy(Request $request, DeploymentEnvironment $environment): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to remove deployment environments.');

        $name = $environment->name;
        $environment->delete();

        app(AuditService::class)->log(
            $request->user(),
            'deployment.environment_deleted',
            'Deployment environment “'.$name.'” removed from the manager.',
        );

        return response()->json(['success' => true, 'message' => 'Environment “'.$name.'” removed.']);
    }

    /**
     * Reach the environment and report its capabilities: directories, git,
     * Node/npm, PHP and Composer.
     */
    public function test(Request $request, DeploymentEnvironment $environment): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to test a deployment environment.');

        try {
            $probe = $this->agents->for($environment)->run($environment, ApprovedOperations::PROBE);
        } catch (Throwable $exception) {
            $probe = null;
            $message = 'The environment could not be reached: '.$exception->getMessage();
        }

        if ($probe === null) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'data' => ['environment' => $this->payload($environment->fresh())],
            ], 422);
        }

        $status = $this->status->status($environment);
        $ok = $probe->ok;

        $environment->forceFill([
            'connection_status' => $ok ? DeploymentEnvironment::STATUS_CONNECTED : DeploymentEnvironment::STATUS_DISCONNECTED,
            'connection_detail' => mb_substr($probe->ok
                ? 'Agent reachable: '.($probe->data['project_root'] ?? $environment->project_dir)
                : (string) ($probe->error ?: 'The agent did not answer.'), 0, 500),
            'last_checked_at' => now(),
        ])->save();

        return response()->json([
            'success' => $ok,
            'message' => $ok
                ? 'The environment answered. Directories and tool versions are listed below.'
                : 'The environment could not be validated: '.$probe->error,
            'data' => [
                'environment' => $this->payload($environment->fresh()),
                'capabilities' => $probe->data['capabilities'] ?? [],
                'versions' => $probe->data['versions'] ?? [],
                'project_root' => $probe->data['project_root'] ?? null,
                'steps' => $probe->steps,
                'repository' => $status,
            ],
        ], $ok ? 200 : 422);
    }

    /** @return array<string, mixed> */
    private function validateEnvironment(Request $request, ?DeploymentEnvironment $existing = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('deployment_environments', 'name')->ignore($existing?->getKey()),
            ],
            'type' => ['required', Rule::in(DeploymentEnvironment::TYPES)],
            'agent_mode' => ['required', Rule::in(DeploymentEnvironment::AGENTS)],
            'endpoint' => ['nullable', 'string', 'max:255'],
            'agent_port' => ['nullable', 'integer', 'between:1,65535'],
            'ssh_user' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'],
            'ssh_private_key' => ['nullable', 'string', 'max:20000'],
            'agent_token' => ['nullable', 'string', 'min:16', 'max:400'],
            'project_dir' => ['required', 'string', 'max:500'],
            'frontend_dir' => ['nullable', 'string', 'max:500'],
            'backend_dir' => ['nullable', 'string', 'max:500'],
            'branch' => ['required', 'string', 'max:160', 'regex:#^[A-Za-z0-9._/-]+$#'],
            'repository_url' => ['nullable', 'string', 'max:255', 'regex:#^(https://|git@|ssh://)#'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(DeploymentEnvironment $environment): array
    {
        return [
            'id' => $environment->id,
            'name' => $environment->name,
            'type' => $environment->type,
            'agent_mode' => $environment->agent_mode,
            'endpoint' => $environment->endpoint,
            'agent_port' => $environment->agent_port,
            'ssh_user' => $environment->ssh_user,
            // Never the secret values themselves.
            'ssh_key_configured' => trim((string) $environment->ssh_private_key) !== '',
            'agent_token_configured' => trim((string) $environment->agent_token) !== '',
            'project_dir' => $environment->project_dir,
            'frontend_dir' => $environment->frontend_dir,
            'backend_dir' => $environment->backend_dir,
            'branch' => $environment->branch,
            'repository_url' => $environment->repository_url,
            'is_active' => $environment->is_active,
            'connection_status' => $environment->connection_status,
            'connection_detail' => $environment->connection_detail,
            'last_checked_at' => $environment->last_checked_at?->toIso8601String(),
            'last_sync_at' => $environment->last_sync_at?->toIso8601String(),
            'last_build_at' => $environment->last_build_at?->toIso8601String(),
            'last_build_status' => $environment->last_build_status,
            'last_build_scope' => $environment->last_build_scope,
            'deployed_commit' => $environment->deployed_commit,
            'deployed_commit_at' => $environment->deployed_commit_at?->toIso8601String(),
        ];
    }
}
