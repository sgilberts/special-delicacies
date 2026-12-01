<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

/**
 * Phase 24 — uniform response surface for the fleet, dispatch and driver APIs.
 * Validation and domain conflicts are 422; an access denial is 403.
 */
trait DeliveryResponses
{
    protected function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'The given data was invalid.',
            'errors' => $errors,
        ], 422);
    }

    protected function attempt(callable $callback): JsonResponse
    {
        try {
            $result = $callback();
        } catch (DomainException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        } catch (AuthorizationException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 403);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }
}
