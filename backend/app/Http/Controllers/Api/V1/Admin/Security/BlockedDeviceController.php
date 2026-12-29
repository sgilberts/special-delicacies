<?php

namespace App\Http\Controllers\Api\V1\Admin\Security;

use App\Models\AccountBlockedDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrative view of account-scoped device blocks.
 *
 * Read-only: a block is created or lifted by the account holder after
 * re-authentication. An administrator can review the history and the reason.
 */
class BlockedDeviceController extends SecurityAdminController
{
    public function index(Request $request): JsonResponse
    {
        $query = AccountBlockedDevice::query()
            ->with(['account', 'device']);

        $this->applySort($query, $request, [
            'blocked_at' => 'blocked_at',
            // Active blocks have no lift date, so ascending lists them first.
            'status' => 'unblocked_at',
        ], 'blocked_at');

        $this->applyAudience($query, $request);

        if ($request->boolean('active_only', true)) {
            $query->whereNull('unblocked_at');
        }

        $page = $query->paginate($this->perPage($request));

        $blocks = collect($page->items())->map(fn (AccountBlockedDevice $block) => [
            'id' => $block->getKey(),
            'account' => $this->accountPayload($block->account),
            'device' => $block->device ? $this->presenter()->deviceSummary($block->device) : null,
            'reason' => $block->reason,
            'blocked_by_type' => $block->blocked_by_type,
            'blocked_at' => $block->blocked_at?->toIso8601String(),
            'unblocked_at' => $block->unblocked_at?->toIso8601String(),
            'unblock_reason' => $block->unblock_reason,
            'active' => $block->isActive(),
        ])->all();

        return response()->json([
            'success' => true,
            'data' => ['blocks' => $blocks],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
