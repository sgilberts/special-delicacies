<?php

namespace App\Services\Deployment;

use App\Exceptions\DeploymentBusyException;
use App\Models\DeploymentEnvironment;
use App\Models\DeploymentOperation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DeploymentService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One synchronisation or build operation: the lock, the history record and the
 * live log.
 *
 * The lock is the same one migrations and seeders use, so a build can never
 * run while another deployment operation is in flight. The record is written
 * before any command starts (status `running`) and updated as output arrives,
 * which is what the page polls for the live log.
 */
final class DeploymentRun
{
    private string $buffer = '';

    private float $lastFlush = 0.0;

    /** @var callable(string): void|null */
    private $listener = null;

    public function __construct(
        public readonly DeploymentOperation $operation,
        private readonly Lock $lock,
    ) {}

    /**
     * Receive every log line as it happens. The streaming endpoints use this to
     * push the live execution log to the browser.
     *
     * @param  callable(string): void  $listener
     */
    public function listen(callable $listener): self
    {
        $this->listener = $listener;

        return $this;
    }

    /**
     * Take the deployment lock and open the history record.
     *
     * @throws DeploymentBusyException when another deployment operation holds the lock
     */
    public static function start(
        string $action,
        ?DeploymentEnvironment $environment,
        ?User $actor,
        ?string $reference = null,
        ?string $previousCommit = null,
    ): self {
        $lock = app(DeploymentService::class)->acquireLock();

        try {
            Cache::put(DeploymentService::LOCK_KEY.':busy', true, 3600);
        } catch (Throwable) {
            // The cache table only exists after migrations; the lock still holds.
        }

        try {
            $accessLabel = request()->attributes->get('deployment_access_label');
            $operation = DeploymentOperation::create([
                'action' => $action,
                'status' => DeploymentOperation::STATUS_RUNNING,
                'actor_type' => $actor ? DeploymentOperation::ACTOR_USER : DeploymentOperation::ACTOR_SYSTEM,
                'actor_id' => $actor?->getKey(),
                'actor_label' => $actor?->email ?? (is_string($accessLabel) && $accessLabel !== '' ? mb_substr('Deployment: '.$accessLabel, 0, 160) : null),
                'environment' => app()->environment(),
                'environment_id' => $environment?->getKey(),
                'reference' => $reference !== null ? mb_substr($reference, 0, 160) : null,
                'previous_commit' => $previousCommit !== null ? mb_substr($previousCommit, 0, 64) : null,
                'summary' => 'Operation started.',
                'output' => '',
                'started_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $lock->release();
            throw $exception;
        }

        return new self($operation, $lock);
    }

    /** Append a line to the live log. Flushed at most twice a second. */
    public function log(string $line): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }

        $this->buffer .= $line."\n";

        if ($this->listener !== null) {
            try {
                ($this->listener)($line);
            } catch (Throwable $exception) {
                Log::warning('Deployment log listener failed.', ['exception' => $exception::class]);
            }
        }

        if (microtime(true) - $this->lastFlush < 0.5) {
            return;
        }

        $this->flush();
    }

    public function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }

        $chunk = $this->buffer;
        $this->buffer = '';
        $this->lastFlush = microtime(true);

        try {
            $operation = $this->operation->fresh();
            if ($operation === null) {
                return;
            }
            $output = trim((string) $operation->output);
            $output = $output === '' ? $chunk : $output."\n".$chunk;
            $operation->forceFill(['output' => mb_substr($output, -12000)])->save();
        } catch (Throwable $exception) {
            Log::warning('Deployment live log could not be updated.', ['exception' => $exception::class]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function finish(bool $ok, string $summary, string $error = '', array $data = [], ?DeploymentEnvironment $environment = null): DeploymentOperation
    {
        $this->flush();

        $operation = $this->operation;
        $finishedAt = now();
        $startedAt = $operation->started_at ?? $finishedAt;

        try {
            $operation->forceFill([
                'status' => $ok ? DeploymentOperation::STATUS_SUCCESS : DeploymentOperation::STATUS_FAILED,
                'summary' => mb_substr($summary, 0, 1000),
                'error' => $error !== '' ? mb_substr(Redactor::clean($error), 0, 4000) : null,
                'finished_at' => $finishedAt,
                'duration_ms' => max(0, $finishedAt->getTimestampMs() - $startedAt->getTimestampMs()),
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('Deployment operation could not be closed.', ['exception' => $exception::class]);
        }

        try {
            app(AuditService::class)->log(
                $operation->actor_id ? User::find($operation->actor_id) : null,
                'deployment.'.$operation->action,
                $summary,
                $environment,
                null,
                array_merge($data, [
                    'success' => $ok,
                    'environment_id' => $operation->environment_id,
                    'previous_commit' => $operation->previous_commit,
                    'new_commit' => $operation->new_commit,
                ]),
            );
        } catch (Throwable $exception) {
            Log::warning('Deployment audit entry could not be recorded.', ['exception' => $exception::class]);
        }

        $this->release();

        return $operation;
    }

    public function release(): void
    {
        try {
            Cache::forget(DeploymentService::LOCK_KEY.':busy');
        } catch (Throwable) {
            // The flag is informational; the lock is what guarantees exclusivity.
        }

        try {
            $this->lock->release();
        } catch (Throwable) {
            // Releasing twice is harmless.
        }
    }
}
