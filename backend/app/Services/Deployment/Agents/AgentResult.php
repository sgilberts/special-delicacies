<?php

namespace App\Services\Deployment\Agents;

/**
 * The outcome of an approved operation on one environment.
 *
 * `steps` keeps every command with its exit code and captured output so the
 * administrator sees exactly what ran. Output is already redacted by the agent.
 */
final class AgentResult
{
    /**
     * @param  list<array{key: string, command: string, exit_code: int, output: string, ok: bool}>  $steps
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly bool $ok,
        public readonly array $steps = [],
        public readonly array $data = [],
        public readonly string $error = '',
    ) {}

    /** @param array<string, mixed> $data */
    public static function success(array $steps = [], array $data = []): self
    {
        return new self(true, $steps, $data);
    }

    public static function failure(string $error, array $steps = [], array $data = []): self
    {
        return new self(false, $steps, $data, $error);
    }

    /** The captured output of every step, for the operation record. */
    public function output(): string
    {
        $lines = [];
        foreach ($this->steps as $step) {
            $lines[] = '$ '.$step['command'];
            if (trim($step['output']) !== '') {
                $lines[] = trim($step['output']);
            }
            if (! $step['ok']) {
                $lines[] = '→ exit '.$step['exit_code'];
            }
        }

        return trim(implode("\n", $lines));
    }

    public function lastOutput(): string
    {
        $last = $this->steps === [] ? null : $this->steps[array_key_last($this->steps)];

        return trim((string) ($last['output'] ?? ''));
    }

    public function failedStep(): ?array
    {
        foreach ($this->steps as $step) {
            if (! $step['ok']) {
                return $step;
            }
        }

        return null;
    }
}
