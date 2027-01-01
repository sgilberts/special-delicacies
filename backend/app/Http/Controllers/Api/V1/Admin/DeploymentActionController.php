<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Deployment\DeploymentAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeploymentActionController extends Controller
{
    /** Run a small, fixed set of deployment commands for a super administrator. */
    public function run(Request $request, string $action): JsonResponse
    {
        app(DeploymentAccessService::class)->assertAuthorized($request, 'Deployment authorization is required to run deployment actions.');

        // Migrations and seeders are handled by DeploymentController, which
        // validates an approved seeder name and the force/normal migration mode.
        // This controller only runs maintenance commands that cannot change the
        // schema or delete data.
        [$command, $confirmation, $arguments] = match ($action) {
            'optimize' => ['optimize', 'OPTIMISE APPLICATION', []],
            'optimize-clear' => ['optimize:clear', 'CLEAR CACHES', []],
            'storage-link' => ['storage:link', 'CREATE STORAGE LINK', []],
            default => abort(404, 'Unknown deployment action.'),
        };

        $request->validate([
            'confirmation' => ['required', 'string', 'in:'.$confirmation],
        ]);

        try {
            if ($action === 'storage-link') {
                // The public disk is the symlink's target; publish it first so
                // the link cannot point at a directory that does not exist.
                File::ensureDirectoryExists(storage_path('app/public'));
            }

            $exitCode = Artisan::call($command, $arguments);
            $output = trim(Artisan::output());

            Log::notice('Deployment artisan action completed.', [
                'action' => $action,
                'command' => $command,
                'exit_code' => $exitCode,
                'user_id' => $request->user()?->getAuthIdentifier(),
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
                'user_id' => $request->user()?->getAuthIdentifier(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The command could not run. Check the backend Laravel log for details.',
            ], 500);
        }
    }
}
