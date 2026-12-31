<?php

namespace App\Services\Deployment\Agents;

use App\Models\DeploymentEnvironment;
use App\Services\Deployment\ApprovedOperations;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The agent for a host that cannot be reached over SSH: a ServBay install on
 * Windows or a shared-hosting account running the agent package.
 *
 * The server sends the operation name and validated parameters only — never a
 * command line — signed with the environment's shared secret. The agent checks
 * the signature and the clock, then runs its own approved command for that
 * operation and returns the output and the deployed commit.
 */
final class HttpAgent implements DeploymentAgent
{
    public function mode(): string
    {
        return DeploymentEnvironment::AGENT_HTTP;
    }

    public function run(DeploymentEnvironment $env, string $operation, array $params = [], ?callable $onOutput = null): AgentResult
    {
        if (! ApprovedOperations::isApproved($operation)) {
            return AgentResult::failure('That operation is not approved for deployment.');
        }

        $endpoint = rtrim(trim((string) $env->endpoint), '/');
        if ($endpoint === '' || preg_match('#^https?://#i', $endpoint) !== 1) {
            return AgentResult::failure('This environment has no agent URL configured. Use the full https address of the agent, for example https://server:9443.');
        }

        $secret = trim((string) $env->agent_token);
        if ($secret === '') {
            return AgentResult::failure('This environment has no agent secret configured, so a signed request cannot be sent.');
        }

        if (preg_match('#^http://#i', $endpoint) === 1 && preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?#i', $endpoint) !== 1) {
            return AgentResult::failure('The agent URL must use https. Only a loopback address may use http during local testing.');
        }

        $payload = [
            'operation' => $operation,
            'params' => $this->safeParams($params),
        ];
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        $onOutput?->__invoke('$ agent '.$endpoint.' — '.$operation);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'X-Deployment-Timestamp' => $timestamp,
                'X-Deployment-Signature' => $signature,
                'X-Deployment-Operation' => $operation,
            ])->timeout(ApprovedOperations::timeout($operation))->withBody($body, 'application/json')
                ->post($endpoint.'/run');
        } catch (Throwable $exception) {
            return AgentResult::failure('The deployment agent could not be reached at '.$endpoint.'. Check the address, the agent service and the firewall.');
        }

        if ($response->status() === 401) {
            return AgentResult::failure('The deployment agent rejected the request signature. Re-copy the agent secret into the environment settings.');
        }

        if (! $response->successful()) {
            $message = (string) ($response->json('error') ?? 'The deployment agent answered '.$response->status().'.');

            return AgentResult::failure(mb_substr($message, 0, 500));
        }

        $data = $response->json();
        if (! is_array($data) || ! array_key_exists('ok', $data)) {
            return AgentResult::failure('The deployment agent returned an unexpected response.');
        }

        $steps = [];
        foreach ((array) ($data['steps'] ?? []) as $step) {
            if (! is_array($step)) {
                continue;
            }
            $steps[] = [
                'key' => (string) ($step['key'] ?? 'step'),
                'command' => (string) ($step['command'] ?? ''),
                'exit_code' => (int) ($step['exit_code'] ?? 0),
                'output' => (string) ($step['output'] ?? ''),
                'ok' => (bool) ($step['ok'] ?? false),
            ];
            $onOutput?->__invoke(trim(($step['command'] ?? '').' → '.($step['output'] ?? '')));
        }

        $result = new AgentResult(
            (bool) $data['ok'],
            $steps,
            is_array($data['data'] ?? null) ? $data['data'] : [],
            (string) ($data['error'] ?? ''),
        );

        return $result->ok ? $result : AgentResult::failure(
            $result->error !== '' ? $result->error : 'The deployment agent reported a failure.',
            $result->steps,
            $result->data,
        );
    }

    /**
     * Only the documented parameters travel to the agent, and none of them is
     * a path: the agent uses its own configured directories.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function safeParams(array $params): array
    {
        $allowed = ['branch', 'url', 'package_manager', 'build_dir', 'locked', 'label', 'message', 'author_name', 'author_email', 'paths'];
        $safe = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $params)) {
                continue;
            }
            if ($key === 'paths' && is_array($params[$key])) {
                $safe[$key] = array_values(array_map('strval', $params[$key]));
            } else {
                $safe[$key] = is_bool($params[$key]) ? $params[$key] : (string) $params[$key];
            }
        }

        return $safe;
    }
}
