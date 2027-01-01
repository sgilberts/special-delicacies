<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\DeploymentBusyException;
use App\Http\Controllers\Controller;
use App\Models\DeploymentEnvironment;
use App\Models\DeploymentOperation;
use App\Services\Deployment\BuildService;
use App\Services\Deployment\DeploymentAccessService;
use App\Services\Deployment\GitPushService;
use App\Services\Deployment\GitSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Run and inspect synchronisation and build operations.
 *
 * Every route is behind independent deployment authorization and the deployment middleware, and
 * both operations require a typed confirmation phrase, so a mis-click cannot
 * start one. The operations share the deployment lock: a second request while
 * one is running is refused with 409 instead of racing it.
 */
class DeploymentRunController extends Controller
{
    private const RUN_ACTIONS = ['github.sync', 'github.push', 'build.frontend', 'build.backend', 'build.full'];

    public function __construct(
        private readonly GitSyncService $sync,
        private readonly GitPushService $push,
        private readonly BuildService $build,
    ) {}

    public function sync(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to synchronise an environment.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'confirmation' => ['required', 'string'],
            'allow_snapshot' => ['sometimes', 'boolean'],
        ]);

        $allowSnapshot = (bool) ($validated['allow_snapshot'] ?? false);
        $phrase = $allowSnapshot ? 'SYNCHRONISE WITH SNAPSHOT' : 'SYNCHRONISE';
        if ($validated['confirmation'] !== $phrase) {
            return response()->json([
                'success' => false,
                'message' => 'Type '.$phrase.' to confirm the synchronisation.',
            ], 422);
        }

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);

        try {
            $result = $this->sync->sync($environment, $request->user(), ['allow_snapshot' => $allowSnapshot]);
        } catch (DeploymentBusyException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'The synchronisation could not run: '.$exception->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => array_merge($result['data'], [
                'code' => $result['code'],
                'operation_id' => $result['operation_id'],
                'environment' => $this->environmentSummary($environment->fresh()),
            ]),
        ], $this->status($result['ok'], $result['code']));
    }

    public function build(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to build an environment.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'scope' => ['required', Rule::in(BuildService::SCOPES)],
            'confirmation' => ['required', 'string', 'in:BUILD APPLICATION'],
            'checks' => ['sometimes', 'boolean'],
            'build_dir' => ['sometimes', 'string', 'max:40', 'regex:#^[A-Za-z0-9._/-]+$#'],
        ]);

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);

        try {
            $result = $this->build->build($environment, $validated['scope'], $request->user(), [
                'checks' => (bool) ($validated['checks'] ?? false),
                'build_dir' => $validated['build_dir'] ?? 'dist',
            ]);
        } catch (DeploymentBusyException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'The build could not run: '.$exception->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => [
                'code' => $result['code'],
                'operation_id' => $result['operation_id'],
                'report' => $result['report'],
                'environment' => $this->environmentSummary($environment->fresh()),
            ],
        ], $result['ok'] ? 200 : 500);
    }

    /**
     * The same synchronisation, streamed as server-sent events so the page can
     * show the live execution log while it runs. The operation record is
     * written either way, so history and other viewers see the same log.
     */
    public function syncStream(Request $request): JsonResponse|StreamedResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to synchronise an environment.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'confirmation' => ['required', 'string'],
            'allow_snapshot' => ['sometimes', 'boolean'],
        ]);

        $allowSnapshot = (bool) ($validated['allow_snapshot'] ?? false);
        $phrase = $allowSnapshot ? 'SYNCHRONISE WITH SNAPSHOT' : 'SYNCHRONISE';
        if ($validated['confirmation'] !== $phrase) {
            return response()->json(['success' => false, 'message' => 'Type '.$phrase.' to confirm the synchronisation.'], 422);
        }

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);
        $user = $request->user();

        return $this->stream(function (callable $emit) use ($environment, $user, $allowSnapshot): array {
            $result = $this->sync->sync($environment, $user, ['allow_snapshot' => $allowSnapshot], $emit);

            return [
                'success' => $result['ok'],
                'message' => $result['message'],
                'data' => array_merge($result['data'], [
                    'code' => $result['code'],
                    'operation_id' => $result['operation_id'],
                    'environment' => $this->environmentSummary($environment->fresh()),
                ]),
            ];
        });
    }

    /** The build, streamed as server-sent events. */
    public function buildStream(Request $request): JsonResponse|StreamedResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to build an environment.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'scope' => ['required', Rule::in(BuildService::SCOPES)],
            'confirmation' => ['required', 'string', 'in:BUILD APPLICATION'],
            'checks' => ['sometimes', 'boolean'],
            'build_dir' => ['sometimes', 'string', 'max:40', 'regex:#^[A-Za-z0-9._/-]+$#'],
        ]);

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);
        $user = $request->user();

        return $this->stream(function (callable $emit) use ($environment, $validated, $user): array {
            $result = $this->build->build($environment, $validated['scope'], $user, [
                'checks' => (bool) ($validated['checks'] ?? false),
                'build_dir' => $validated['build_dir'] ?? 'dist',
            ], $emit);

            return [
                'success' => $result['ok'],
                'message' => $result['message'],
                'data' => [
                    'code' => $result['code'],
                    'operation_id' => $result['operation_id'],
                    'report' => $result['report'],
                    'environment' => $this->environmentSummary($environment->fresh()),
                ],
            ];
        });
    }

    /** Commit safe local changes and push HEAD to GitHub (JSON). */
    public function push(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to push to GitHub.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'message' => ['required', 'string', 'min:3', 'max:500'],
            'confirmation' => ['required', 'string', 'in:COMMIT AND PUSH'],
        ]);

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);

        try {
            $result = $this->push->push($environment, $request->user(), $validated['message']);
        } catch (DeploymentBusyException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            return response()->json([
                'success' => false,
                'message' => 'The commit and push could not run: '.$exception->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['message'],
            'data' => array_merge($result['data'], [
                'code' => $result['code'],
                'operation_id' => $result['operation_id'],
                'environment' => $this->environmentSummary($environment->fresh()),
            ]),
        ], $this->status($result['ok'], $result['code']));
    }

    /** Commit safe local changes and push HEAD to GitHub (server-sent events). */
    public function pushStream(Request $request): JsonResponse|StreamedResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to push to GitHub.');

        $validated = $request->validate([
            'environment_id' => ['required', 'integer', 'exists:deployment_environments,id'],
            'message' => ['required', 'string', 'min:3', 'max:500'],
            'confirmation' => ['required', 'string', 'in:COMMIT AND PUSH'],
        ]);

        $environment = DeploymentEnvironment::query()->findOrFail($validated['environment_id']);
        $user = $request->user();
        $message = (string) $validated['message'];

        return $this->stream(function (callable $emit) use ($environment, $user, $message): array {
            $result = $this->push->push($environment, $user, $message, $emit);

            return [
                'success' => $result['ok'],
                'message' => $result['message'],
                'data' => array_merge($result['data'], [
                    'code' => $result['code'],
                    'operation_id' => $result['operation_id'],
                    'environment' => $this->environmentSummary($environment->fresh()),
                ]),
            ];
        });
    }

    /**
     * Stream one operation as server-sent events: a `log` event per output
     * line, then one `result` event. A client that cannot stream falls back to
     * the plain JSON endpoints, which run the same service.
     *
     * @param  callable(callable(string): void): array<string, mixed>  $work
     */
    private function stream(callable $work): StreamedResponse
    {
        return response()->stream(function () use ($work): void {
            $emit = static function (string $line): void {
                echo 'event: log'."\n"
                    .'data: '.json_encode(['line' => $line], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                @flush();
            };

            echo ": stream open\n\n";
            @flush();

            try {
                $result = $work($emit);
            } catch (DeploymentBusyException $exception) {
                $result = ['success' => false, 'message' => $exception->getMessage(), 'data' => ['code' => 'busy']];
            } catch (Throwable $exception) {
                $result = ['success' => false, 'message' => 'The operation could not run: '.$exception->getMessage(), 'data' => ['code' => 'exception']];
            }

            echo 'event: result'."\n"
                .'data: '.json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n\n";
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** One operation, polled by the page while a run is in flight. */
    public function show(Request $request, DeploymentOperation $operation): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to read deployment operations.');

        $environment = $operation->environment_id !== null
            ? DeploymentEnvironment::query()->find($operation->environment_id)
            : null;

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $operation->id,
                'action' => $operation->action,
                'status' => $operation->status,
                'actor' => $operation->actor_label ?? ($operation->actor_type === DeploymentOperation::ACTOR_SYSTEM ? 'System / deployment' : 'Administrator'),
                'environment' => $environment?->name ?? $operation->reference,
                'reference' => $operation->reference,
                'previous_commit' => $operation->previous_commit,
                'new_commit' => $operation->new_commit,
                'summary' => $operation->summary,
                'output' => $operation->output,
                'error' => $operation->error,
                'duration_ms' => $operation->duration_ms,
                'started_at' => $operation->started_at?->toIso8601String(),
                'finished_at' => $operation->finished_at?->toIso8601String(),
            ],
        ]);
    }

    /** Deployment history for the Sync & Build Manager. */
    public function history(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to read deployment history.');

        $validated = $request->validate([
            'environment_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = DeploymentOperation::query()
            ->whereIn('action', self::RUN_ACTIONS)
            ->when(isset($validated['environment_id']), fn ($builder) => $builder->where('environment_id', $validated['environment_id']))
            ->latest('id')
            ->limit($validated['limit'] ?? 25);

        $names = DeploymentEnvironment::query()->pluck('name', 'id');

        return response()->json([
            'success' => true,
            'data' => $query->get()->map(fn (DeploymentOperation $operation): array => [
                'id' => $operation->id,
                'action' => $operation->action,
                'status' => $operation->status,
                'actor' => $operation->actor_label ?? ($operation->actor_type === DeploymentOperation::ACTOR_SYSTEM ? 'System / deployment' : 'Administrator'),
                'environment' => $operation->environment_id !== null ? ($names[$operation->environment_id] ?? $operation->reference) : $operation->reference,
                'previous_commit' => $operation->previous_commit,
                'new_commit' => $operation->new_commit,
                'summary' => $operation->summary,
                'error' => $operation->error,
                'duration_ms' => $operation->duration_ms,
                'started_at' => $operation->started_at?->toIso8601String(),
                'finished_at' => $operation->finished_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    private function status(bool $ok, string $code): int
    {
        if ($ok) {
            return 200;
        }

        return match ($code) {
            'local_changes', 'diverged', 'snapshot_failed', 'stash_failed' => 409,
            'unreachable', 'inactive', 'git_identity_missing', 'invalid_message', 'stage_failed', 'stage_read_failed',
            'unstage_failed', 'commit_failed', 'commit_verification_failed', 'push_failed' => 422,
            'push_verification_failed' => 409,
            default => 500,
        };
    }

    /** @return array<string, mixed> */
    private function environmentSummary(DeploymentEnvironment $environment): array
    {
        return [
            'id' => $environment->id,
            'name' => $environment->name,
            'type' => $environment->type,
            'branch' => $environment->branch,
            'connection_status' => $environment->connection_status,
            'last_sync_at' => $environment->last_sync_at?->toIso8601String(),
            'last_build_at' => $environment->last_build_at?->toIso8601String(),
            'last_build_status' => $environment->last_build_status,
            'last_build_scope' => $environment->last_build_scope,
            'deployed_commit' => $environment->deployed_commit,
        ];
    }
}
