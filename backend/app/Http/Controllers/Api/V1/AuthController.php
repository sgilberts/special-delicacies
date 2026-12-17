<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Models\ChatAgentPresence;
use App\Models\TwoFactorChallenge;
use App\Services\ApiTokenSession;
use App\Services\CompatiblePasswordHasher;
use App\Services\GhanaPhoneNumber;
use App\Services\TwoFactor\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    /**
     * Authenticate administrative user and return Sanctum Bearer token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        $user = User::where('email', $credentials['email'])->first();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'No account found with that email address.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (! app(CompatiblePasswordHasher::class)->checkAndRehash($user, $credentials['password'])) {
            return response()->json([
                'success' => false,
                'message' => 'Incorrect password. Please try again.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Your account is deactivated. Contact the Super Admin.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Staff accounts with an assigned operational role may use the staff console.
        $user->loadMissing(['roles.permissions']);
        if ($user->roles()->doesntExist()) {
            return response()->json([
                'success' => false,
                'message' => 'Access denied. This account has no assigned staff role.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Two-factor authentication is mandatory for every staff account,
        // including Super Administrators. Password verification alone never
        // issues a privileged session: an unenrolled account is restricted to
        // the enrollment flow and an enrolled account must pass the second
        // factor (or present a trusted device that already did).
        $twoFactor = app(TwoFactorService::class);

        if (! $twoFactor->isEnabled($user)) {
            $challenge = $twoFactor->createChallenge($user, TwoFactorChallenge::PURPOSE_ENROLLMENT, $request);

            return response()->json([
                'success' => true,
                'message' => 'Two-factor authentication is required for staff accounts. Set up your authenticator app to continue.',
                'data' => [
                    'two_factor_enrollment_required' => true,
                    'challenge' => $challenge,
                ],
            ]);
        }

        if ($twoFactor->matchingTrustedDevice($user, $request) === null) {
            $challenge = $twoFactor->createChallenge($user, TwoFactorChallenge::PURPOSE_LOGIN, $request);

            return response()->json([
                'success' => true,
                'message' => 'Enter the current code from your authenticator app to finish signing in.',
                'data' => [
                    'two_factor_required' => true,
                    'methods' => ['authenticator', 'recovery_code'],
                    'challenge' => $challenge,
                ],
            ]);
        }

        $twoFactor->record($user, 'two_factor_trusted_device_login', $request);

        return $this->completeStaffLogin($user, $request);
    }

    /**
     * Issue the staff Sanctum session once every required factor has passed.
     * Shared by the password step, the second-factor step and the mandatory
     * enrollment step so the response contract stays identical.
     */
    public function completeStaffLogin(User $user, Request $request, array $extra = []): JsonResponse
    {
        $user->loadMissing(['roles.permissions']);
        $remember = $request->boolean('remember');
        $session = app(ApiTokenSession::class)->issue($user, 'admin-token', $remember);

        $response = response()->json([
            'success' => true,
            'message' => 'Authenticated successfully.',
            'data' => array_merge([
                'token' => $remember ? null : $session['token'],
                'user' => $this->userPayload($user),
            ], $extra),
        ]);

        return $remember
            ? app(ApiTokenSession::class)->attachRememberCookie($response, ApiTokenSession::STAFF_COOKIE, $session['token'], $session['minutes'], $request)
            : app(ApiTokenSession::class)->clearRememberCookie($response, ApiTokenSession::STAFF_COOKIE, $request);
    }

    /** @return array<string, mixed> */
    public function userPayload(User $user): array
    {
        $user->loadMissing(['roles.permissions']);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'email_verified_at' => $user->email_verified_at,
            'phone_verified_at' => $user->phone_verified_at,
            'profile_photo_url' => $user->profile_photo_path ? asset('storage/'.$user->profile_photo_path) : null,
            'is_active' => $user->is_active,
            'roles' => $user->roles->pluck('slug')->all(),
            'permissions' => $user->effectivePermissionSlugs(),
            'two_factor_enabled' => $user->hasEnabledTwoFactor(),
        ];
    }

    /**
     * Return current authenticated user profile and roles.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => $this->userPayload($user),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['sometimes', 'required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'unique:users,phone,'.$user->id],
            'current_password' => ['required_with:new_password', 'string'],
            'new_password' => ['sometimes', 'required', 'string', 'min:8', 'confirmed'],
            'profile_photo' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        if (isset($validated['new_password']) && ! app(CompatiblePasswordHasher::class)->checkAndRehash($user, $validated['current_password'] ?? '')) {
            return response()->json(['success' => false, 'message' => 'The current password is incorrect.', 'errors' => ['current_password' => ['The current password is incorrect.']]], 422);
        }

        if (isset($validated['email']) && mb_strtolower(trim($validated['email'])) !== mb_strtolower((string) $user->email)) {
            $user->email_verified_at = null;
        }
        if (isset($validated['phone']) && ! GhanaPhoneNumber::sameNumber((string) $validated['phone'], $user->phone)) {
            $user->phone_verified_at = null;
        }
        foreach (['name', 'email', 'phone'] as $field) {
            if (array_key_exists($field, $validated)) $user->{$field} = $validated[$field];
        }
        if (isset($validated['new_password'])) {
            $user->password = $validated['new_password'];
            // A password change invalidates remembered browsers, which must
            // re-verify the second factor on their next sign-in.
            app(TwoFactorService::class)->revokeAllDevices($user);
        }
        if ($request->hasFile('profile_photo')) {
            if ($user->profile_photo_path) \Illuminate\Support\Facades\Storage::disk('public')->delete($user->profile_photo_path);
            $user->profile_photo_path = $request->file('profile_photo')->store('user-avatars', 'public');
        }
        $user->save();

        return response()->json(['success' => true, 'message' => 'Profile updated successfully.', 'data' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone,
            'is_active' => $user->is_active, 'profile_photo_url' => $user->profile_photo_path ? asset('storage/'.$user->profile_photo_path) : null,
            'email_verified_at' => $user->email_verified_at, 'phone_verified_at' => $user->phone_verified_at,
            'roles' => $user->roles->pluck('slug')->all(),
            'permissions' => $user->effectivePermissionSlugs(),
        ]]);
    }

    /**
     * Log out authenticated user by revoking current token.
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user && $user->hasPermission('chat.receive')) {
            ChatAgentPresence::updateOrCreate(['user_id' => $user->id], ['status' => 'offline', 'last_seen_at' => now()]);
        }

        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        $response = response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
        return app(ApiTokenSession::class)->clearRememberCookie($response, ApiTokenSession::STAFF_COOKIE, $request);
    }
}
