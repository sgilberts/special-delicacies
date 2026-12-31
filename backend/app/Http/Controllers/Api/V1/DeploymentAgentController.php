<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeploymentEnvironment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The inbound side of the signed agent protocol.
 *
 * The agent package that runs on a ServBay machine or a shared-hosting account
 * checks in here with the environment's shared secret. The request is signed
 * over the timestamp and the exact body, so a replayed or altered call is
 * rejected; a call older than five minutes is refused outright. Nothing in the
 * body can select a command — this endpoint only records the agent's own state.
 */
class DeploymentAgentController extends Controller
{
    private const MAX_AGE_SECONDS = 300;

    public function heartbeat(Request $request): JsonResponse
    {
        $timestamp = (string) $request->header('X-Deployment-Timestamp', '');
        $signature = (string) $request->header('X-Deployment-Signature', '');
        $identifier = (string) $request->header('X-Deployment-Environment', '');
        $raw = $request->getContent();

        if ($timestamp === '' || $signature === '' || $identifier === '') {
            return response()->json(['ok' => false, 'error' => 'The agent request is missing its signature headers.'], 401);
        }

        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::MAX_AGE_SECONDS) {
            return response()->json(['ok' => false, 'error' => 'The agent clock is outside the accepted window. Check the server time.'], 401);
        }

        $environment = DeploymentEnvironment::query()
            ->where('agent_mode', DeploymentEnvironment::AGENT_HTTP)
            ->where(function ($query) use ($identifier): void {
                $query->where('id', ctype_digit($identifier) ? (int) $identifier : 0)
                    ->orWhere('name', $identifier);
            })
            ->first();

        if ($environment === null || trim((string) $environment->agent_token) === '') {
            return response()->json(['ok' => false, 'error' => 'Unknown deployment agent.'], 401);
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$raw, (string) $environment->agent_token);
        if (! hash_equals($expected, $signature)) {
            Log::warning('Deployment agent heartbeat rejected: signature mismatch.', [
                'environment_id' => $environment->id,
            ]);

            return response()->json(['ok' => false, 'error' => 'The request signature did not match.'], 401);
        }

        $payload = json_decode($raw, true);
        $payload = is_array($payload) ? $payload : [];
        $commit = is_string($payload['commit'] ?? null) ? mb_substr($payload['commit'], 0, 64) : null;

        $attributes = [
            'connection_status' => DeploymentEnvironment::STATUS_CONNECTED,
            'connection_detail' => mb_substr(sprintf(
                'Agent checked in%s%s.',
                isset($payload['agent_version']) ? ' (v'.$payload['agent_version'].')' : '',
                isset($payload['project_root']) ? ' at '.$payload['project_root'] : '',
            ), 0, 500),
            'last_checked_at' => now(),
        ];

        if ($commit !== null && preg_match('/^[0-9a-f]{7,40}$/', $commit) === 1 && $commit !== $environment->deployed_commit) {
            $attributes['deployed_commit'] = $commit;
            $attributes['deployed_commit_at'] = now();
        }

        $environment->forceFill($attributes)->save();

        return response()->json([
            'ok' => true,
            'data' => [
                'environment' => $environment->name,
                'received_at' => now()->toIso8601String(),
            ],
        ]);
    }
}
