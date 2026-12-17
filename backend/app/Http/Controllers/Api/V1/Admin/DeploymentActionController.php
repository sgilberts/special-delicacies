<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class DeploymentActionController extends Controller
{
    /** Run a small, fixed set of deployment commands for a super administrator. */
    public function run(Request $request, string $action): JsonResponse
    {
        abort_unless($request->user()?->hasRole('super-admin'), 403, 'Only a super administrator can run deployment actions.');

        [$command, $confirmation, $arguments] = match ($action) {
            'optimize-clear' => ['optimize:clear', 'CLEAR CACHES', []],
            'storage-link' => ['storage:link', 'CREATE STORAGE LINK', []],
            'migrate' => ['migrate', 'RUN MIGRATIONS', ['--force' => true]],
            'migrate-plain' => ['migrate', 'RUN MIGRATIONS', []],
            'seed' => ['db:seed', 'RUN ALL SEEDERS', ['--force' => true]],
            default => abort(404, 'Unknown deployment action.'),
        };

        $request->validate([
            'confirmation' => ['required', 'string', 'in:'.$confirmation],
        ]);

        // Plain `php artisan migrate` asks for interactive confirmation in
        // production. An HTTP request has no console input, so Laravel would
        // cancel it; explain that instead of surfacing "Command canceled."
        if ($action === 'migrate-plain' && app()->environment('production')) {
            return response()->json([
                'success' => false,
                'message' => 'php artisan migrate needs --force in production. Use “Migrate all tables” or run it from the server console.',
                'data' => ['action' => $action, 'command' => 'php artisan migrate', 'output' => ''],
            ], 422);
        }

        try {
            $exitCode = Artisan::call($command, $arguments);
            $output = trim(Artisan::output());

            Log::notice('Deployment artisan action completed.', [
                'action' => $action,
                'command' => $command,
                'exit_code' => $exitCode,
                'user_id' => $request->user()->getAuthIdentifier(),
            ]);

            return response()->json([
                'success' => $exitCode === 0,
                'data' => [
                    'action' => $action,
                    'command' => 'php artisan '.$command,
                    'output' => mb_substr($output !== '' ? $output : 'Command finished with no output.', 0, 12000),
                ],
                'message' => $exitCode === 0 ? 'Command completed successfully.' : 'The command returned a failure status.',
            ], $exitCode === 0 ? 200 : 500);
        } catch (Throwable $exception) {
            Log::error('Deployment artisan action failed.', [
                'action' => $action,
                'command' => $command,
                'user_id' => $request->user()->getAuthIdentifier(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The command could not run. Check the backend Laravel log for details.',
            ], 500);
        }
    }
}
