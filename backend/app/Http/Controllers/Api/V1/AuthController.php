<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Models\ChatAgentPresence;
use App\Services\ApiTokenSession;
use App\Services\GhanaPhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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

        if (! Hash::check($credentials['password'], $user->password)) {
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

        // Load roles and permissions
        $user->loadMissing(['roles.permissions']);
        $roles = $user->roles->pluck('slug')->all();
        $permissions = $user->effectivePermissionSlugs();

        // Staff accounts with an assigned operational role may use the staff console.
        if ($user->roles()->doesntExist()) {
            return response()->json([
                'success' => false,
                'message' => 'Access denied. This account has no assigned staff role.',
            ], Response::HTTP_FORBIDDEN);
        }

        $remember = $request->boolean('remember');
        $session = app(ApiTokenSession::class)->issue($user, 'admin-token', $remember);

        $response = response()->json([
            'success' => true,
            'message' => 'Authenticated successfully.',
            'data' => [
                'token' => $remember ? null : $session['token'],
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'email_verified_at' => $user->email_verified_at,
                    'phone_verified_at' => $user->phone_verified_at,
                    'profile_photo_url' => $user->profile_photo_path ? asset('storage/'.$user->profile_photo_path) : null,
                    'is_active' => $user->is_active,
                    'roles' => $roles,
                    'permissions' => $permissions,
                ],
            ],
        ]);

        return $remember
            ? app(ApiTokenSession::class)->attachRememberCookie($response, ApiTokenSession::STAFF_COOKIE, $session['token'], $session['minutes'], $request)
            : app(ApiTokenSession::class)->clearRememberCookie($response, ApiTokenSession::STAFF_COOKIE, $request);
    }

    /**
     * Return current authenticated user profile and roles.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        $user->loadMissing(['roles.permissions']);

        $roles = $user->roles->pluck('slug')->all();
        $permissions = $user->effectivePermissionSlugs();

        $response = response()->json([
            'success' => true,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'email_verified_at' => $user->email_verified_at,
                'phone_verified_at' => $user->phone_verified_at,
                'profile_photo_url' => $user->profile_photo_path ? asset('storage/'.$user->profile_photo_path) : null,
                'is_active' => $user->is_active,
                'roles' => $roles,
                'permissions' => $permissions,
            ],
        ]);

        return $response;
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

        if (isset($validated['new_password']) && ! Hash::check($validated['current_password'] ?? '', $user->password)) {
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
        if (isset($validated['new_password'])) $user->password = $validated['new_password'];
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

        // A stateful Sanctum request is authenticated by the web session rather
        // than a personal access token. Invalidate that session too, otherwise a
        // remembered or stateful login survives logout.
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $response = response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
        return app(ApiTokenSession::class)->clearRememberCookie($response, ApiTokenSession::STAFF_COOKIE, $request);
    }
}
