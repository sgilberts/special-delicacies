<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Deployment\DeploymentAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Read and update the backend hosting URLs that Laravel resolves from `.env`.
 *
 * Only the three deployment URLs shown on the deployment control panel are
 * writable here; every other environment value (including secrets) stays
 * untouched on the server.
 */
class DeploymentSettingsController extends Controller
{
    private const SETTINGS = [
        'app_url' => 'APP_URL',
        'cors_allowed_origins' => 'CORS_ALLOWED_ORIGINS',
        'sanctum_stateful_domains' => 'SANCTUM_STATEFUL_DOMAINS',
        'frontend_url' => 'FRONTEND_URL',
        'reverb_host' => 'REVERB_HOST',
        'reverb_port' => 'REVERB_PORT',
        'reverb_scheme' => 'REVERB_SCHEME',
    ];

    /** Current values of the writable hosting URLs. */
    public function show(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to view deployment settings.');

        return response()->json(['data' => $this->currentValues()]);
    }

    /** Persist the hosting URLs to the backend `.env` and clear cached config. */
    public function update(Request $request): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to update deployment settings.');

        $validated = $request->validate([
            'app_url' => ['required', 'string', 'max:255', 'url:http,https'],
            'cors_allowed_origins' => ['required', 'string', 'max:2000'],
            'sanctum_stateful_domains' => ['required', 'string', 'max:1000'],
            // The remaining deployment endpoints are optional: a caller that
            // only edits the three original URLs keeps them untouched.
            'frontend_url' => ['sometimes', 'nullable', 'string', 'max:255', 'url:http,https'],
            'reverb_host' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9.-]*$/'],
            'reverb_port' => ['sometimes', 'nullable', 'integer', 'between:1,65535'],
            'reverb_scheme' => ['sometimes', 'nullable', 'in:http,https'],
        ]);

        $origins = $this->splitList($validated['cors_allowed_origins']);
        $domains = $this->splitList($validated['sanctum_stateful_domains']);

        $errors = [];
        foreach ($origins as $origin) {
            if (! preg_match('#^https?://[^\s/]+/?$#i', $origin)) {
                $errors['cors_allowed_origins'][] = "“{$origin}” is not a valid origin. Use one http(s) origin per entry, separated by commas.";
            }
        }
        foreach ($domains as $domain) {
            if (! preg_match('/^(\*\.)?[A-Za-z0-9.-]+(:\d{1,5})?$/', $domain)) {
                $errors['sanctum_stateful_domains'][] = "“{$domain}” is not a valid domain. Use host[:port] entries separated by commas.";
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $path = app()->environmentFilePath();
        if (! is_file($path) || ! is_writable($path)) {
            return response()->json([
                'success' => false,
                'message' => 'The backend .env file is not writable. Update it on the server or check file permissions.',
            ], 500);
        }

        $contents = (string) file_get_contents($path);
        $contents = $this->setEnvValue($contents, 'APP_URL', rtrim(trim($validated['app_url']), '/'));
        $contents = $this->setEnvValue($contents, 'CORS_ALLOWED_ORIGINS', implode(',', array_map(static fn (string $origin): string => rtrim($origin, '/'), $origins)));
        $contents = $this->setEnvValue($contents, 'SANCTUM_STATEFUL_DOMAINS', implode(',', $domains));

        // Optional endpoint settings are written only when a value is supplied,
        // so an empty field never blanks a working environment entry.
        foreach (['frontend_url', 'reverb_host', 'reverb_port', 'reverb_scheme'] as $field) {
            $value = trim((string) ($validated[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            if ($field === 'frontend_url') {
                $value = rtrim($value, '/');
            }
            $contents = $this->setEnvValue($contents, self::SETTINGS[$field], $value);
        }

        if (file_put_contents($path, $contents, LOCK_EX) === false) {
            return response()->json([
                'success' => false,
                'message' => 'The backend .env file could not be written.',
            ], 500);
        }

        try {
            Artisan::call('config:clear');
        } catch (Throwable $exception) {
            Log::warning('Could not clear cached config after deployment settings update.', [
                'exception' => $exception::class,
                'user_id' => $request->user()?->getAuthIdentifier(),
            ]);
        }

        Log::notice('Deployment hosting settings updated.', [
            'keys' => array_values(self::SETTINGS),
            'user_id' => $request->user()?->getAuthIdentifier(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Backend hosting URLs saved and cached config cleared.',
            'data' => $this->currentValues(),
        ]);
    }

    /** @return array<string, string> */
    private function currentValues(): array
    {
        $path = app()->environmentFilePath();
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        $values = [];
        foreach (self::SETTINGS as $field => $key) {
            $values[$field] = '';
            if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $contents, $matches) === 1) {
                $values[$field] = trim($matches[1], " \t\"'");
            }
        }

        return $values;
    }

    /** @return list<string> */
    private function splitList(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== ''));
    }

    /** Replace one KEY=value line in the env file, appending it when absent. */
    private function setEnvValue(string $contents, string $key, string $value): string
    {
        $line = $key.'='.$value;
        $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

        if (preg_match($pattern, $contents) === 1) {
            return (string) preg_replace($pattern, $line, $contents, 1);
        }

        return rtrim($contents, "\n").PHP_EOL.$line.PHP_EOL;
    }
}
