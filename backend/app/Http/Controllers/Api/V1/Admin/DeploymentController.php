<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\DeploymentBusyException;
use App\Http\Controllers\Controller;
use App\Services\DeploymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Deployment management for an authorised administrator.
 *
 * Three checks gate every action, in this order: the feature must be switched
 * on (route middleware), the caller must be a Super Administrator (route
 * middleware), and the requested operation must be permitted in the current
 * state (validated here — an approved seeder name, a known migration mode).
 */
class DeploymentController extends Controller
{
    public function __construct(private readonly DeploymentService $deployment) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->deployment->status($request->user()),
        ]);
    }

    public function migrate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', Rule::in(['normal', 'force'])],
            'confirmation' => ['required', 'string', 'in:RUN MIGRATIONS'],
        ]);

        try {
            $result = $this->deployment->migrate($validated['mode'] === 'force', $request->user());

            return response()->json([
                'success' => $result['success'],
                'message' => $result['success'] ? 'Migration run completed.' : 'The migration run did not complete.',
                'data' => $result,
            ], $result['success'] ? 200 : 500);
        } catch (DeploymentBusyException $exception) {
            return $this->busy($exception);
        } catch (Throwable $exception) {
            return $this->failed($exception, 'migrate');
        }
    }

    public function seed(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'seeder' => ['required', 'string', Rule::in(array_keys(DeploymentService::SEEDERS))],
            'confirmation' => ['required', 'string', 'in:RUN SEEDER'],
        ]);

        try {
            $result = $this->deployment->seed($validated['seeder'], $request->user());

            return response()->json([
                'success' => $result['success'],
                'message' => $result['success'] ? $result['label'].' seeded.' : 'The seeder did not complete.',
                'data' => $result,
            ], $result['success'] ? 200 : 500);
        } catch (DeploymentBusyException $exception) {
            return $this->busy($exception);
        } catch (Throwable $exception) {
            return $this->failed($exception, 'seed');
        }
    }

    public function operations(Request $request): JsonResponse
    {
        $limit = (int) $request->query('limit', 20);

        return response()->json([
            'success' => true,
            'data' => $this->deployment->operations($limit),
        ]);
    }

    private function busy(DeploymentBusyException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $exception->getMessage(),
        ], 409);
    }

    private function failed(Throwable $exception, string $action): JsonResponse
    {
        Log::error('Deployment action failed.', [
            'action' => $action,
            'exception' => $exception::class,
        ]);

        return response()->json([
            'success' => false,
            'message' => 'The deployment action could not run. Check the backend log for details.',
        ], 500);
    }
}
