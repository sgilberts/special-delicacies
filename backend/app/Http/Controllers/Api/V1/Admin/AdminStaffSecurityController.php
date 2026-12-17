<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Read-only 2FA status for a staff account plus the narrowly authorized,
 * audited reset used when a staff member has lost their authenticator. The
 * authenticator secret and recovery codes are never exposed here.
 */
class AdminStaffSecurityController extends Controller
{
    public function __construct(private readonly TwoFactorService $twoFactor) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $staff = User::query()->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => array_merge($this->twoFactor->status($staff), [
                'id' => $staff->id,
                'name' => $staff->name,
                'email' => $staff->email,
            ]),
        ]);
    }

    public function reset(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:255'],
        ]);

        $staff = User::query()->findOrFail($id);
        /** @var User $actor */
        $actor = $request->user();

        if ((int) $staff->id === (int) $actor->id) {
            throw ValidationException::withMessages(['reason' => ['Use your own account security settings to change your authenticator.']]);
        }

        if (! $staff->hasEnabledTwoFactor()) {
            throw ValidationException::withMessages(['reason' => ['This staff account has no active two-factor enrollment to reset.']]);
        }

        $this->twoFactor->resetEnrollment($staff, $request, $actor, $validated['reason']);

        return response()->json([
            'success' => true,
            'message' => 'Two-factor authentication was reset. The staff member must enroll again at their next sign-in.',
            'data' => $this->twoFactor->status($staff->fresh()),
        ]);
    }
}
