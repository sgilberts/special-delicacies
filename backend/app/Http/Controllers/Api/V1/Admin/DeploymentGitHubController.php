<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeploymentEnvironment;
use App\Models\DeploymentGitHubSetting;
use App\Services\AuditService;
use App\Services\Deployment\DeploymentAccessService;
use App\Services\Deployment\RepositoryStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The GitHub connection for the Sync & Build Manager.
 *
 * The stored token is write-only from the API's point of view: responses say
 * whether one exists and where it comes from, never the value itself. Nothing
 * here reads or writes the repository — the connection test is a read.
 */
class DeploymentGitHubController extends Controller
{
    public function __construct(private readonly RepositoryStatusService $status) {}

    public function show(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to view the GitHub connection.');

        return response()->json(['success' => true, 'data' => $this->payload(DeploymentGitHubSetting::current())]);
    }

    public function update(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to configure the GitHub connection.');

        $validated = $request->validate([
            'repository_owner' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/'],
            'repository_name' => ['required', 'string', 'max:160', 'regex:/^[A-Za-z0-9._-]+$/'],
            'repository_url' => ['required', 'string', 'max:255', 'regex:#^(https://|git@|ssh://)#'],
            'branch' => ['required', 'string', 'max:160', 'regex:#^[A-Za-z0-9._/-]+$#'],
            'auth_method' => ['required', Rule::in([DeploymentGitHubSetting::AUTH_TOKEN, DeploymentGitHubSetting::AUTH_NONE])],
            'token' => ['nullable', 'string', 'max:400'],
            'clear_token' => ['sometimes', 'boolean'],
        ]);

        $settings = DeploymentGitHubSetting::current();
        $previous = $settings->only(['repository_owner', 'repository_name', 'repository_url', 'branch', 'auth_method']);

        $settings->fill([
            'repository_owner' => $validated['repository_owner'],
            'repository_name' => $validated['repository_name'],
            'repository_url' => $validated['repository_url'],
            'branch' => $validated['branch'],
            'auth_method' => $validated['auth_method'],
        ]);

        if (($validated['clear_token'] ?? false) === true) {
            $settings->token = null;
        } elseif (isset($validated['token']) && trim((string) $validated['token']) !== '') {
            // Stored with the encrypted cast; the value never leaves the server.
            $settings->token = trim((string) $validated['token']);
        }

        $settings->save();

        app(AuditService::class)->log(
            $request->user(),
            'deployment.github_settings',
            'GitHub connection settings updated.',
            $settings,
            $previous,
            $settings->only(['repository_owner', 'repository_name', 'repository_url', 'branch', 'auth_method']),
        );

        return response()->json([
            'success' => true,
            'message' => 'GitHub connection settings saved.',
            'data' => $this->payload($settings->fresh()),
        ]);
    }

    /** Test GitHub Connection: credential, repository access, branch, permissions. */
    public function test(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to test the GitHub connection.');

        $validated = $request->validate([
            'environment_id' => ['nullable', 'integer', 'exists:deployment_environments,id'],
        ]);

        $environment = isset($validated['environment_id'])
            ? DeploymentEnvironment::query()->find($validated['environment_id'])
            : null;

        try {
            $result = $this->status->testConnection($environment);
        } catch (Throwable $exception) {
            $result = ['ok' => false, 'message' => 'The connection test could not run: '.$exception->getMessage(), 'source' => 'none'];
        }

        return response()->json([
            'success' => (bool) $result['ok'],
            'message' => (string) $result['message'],
            'data' => $result,
        ], $result['ok'] ? 200 : 422);
    }

    /** Refresh Repository Status / View Changes for one environment. */
    public function status(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to read repository status.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'refresh' => ['sometimes', 'boolean'],
        ]);

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);

        try {
            $payload = $this->status->status($environment, (bool) ($validated['refresh'] ?? false));
        } catch (Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Repository status could not be read: '.$exception->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => (bool) ($payload['connection']['ok'] ?? false),
            'message' => (string) ($payload['connection']['message'] ?? ''),
            'data' => $payload,
        ], ($payload['connection']['ok'] ?? false) ? 200 : 502);
    }

    /** @return array<string, mixed> */
    private function payload(DeploymentGitHubSetting $settings): array
    {
        return [
            'repository_owner' => $settings->repository_owner,
            'repository_name' => $settings->repository_name,
            'full_name' => $settings->fullName(),
            'repository_url' => DeploymentGitHubSetting::stripCredential((string) $settings->repository_url),
            'branch' => $settings->branch,
            'auth_method' => $settings->auth_method,
            // Never the token itself.
            'token_configured' => trim((string) $settings->token) !== '',
            'token_source' => trim((string) $settings->token) !== ''
                ? 'panel'
                : (trim((string) config('services.github.token', '')) !== '' ? 'environment' : 'none'),
            'credential_configured' => $settings->hasCredential(),
            'last_tested_at' => $settings->last_tested_at?->toIso8601String(),
            'last_test_ok' => $settings->last_test_ok,
            'last_test_message' => $settings->last_test_message,
            'last_fetched_commit' => $settings->last_fetched_commit,
            'last_fetched_commit_message' => $settings->last_fetched_commit_message,
            'last_fetched_at' => $settings->last_fetched_at?->toIso8601String(),
        ];
    }
}
