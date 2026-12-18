<?php

namespace App\Http\Controllers;

use App\Http\Requests\GoogleAuthRequest;
use App\Http\Requests\LinkGoogleAccountRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\GoogleIdTokenVerifier;
use App\Services\LoginLockout;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GoogleAuthController extends Controller
{
    public function __construct(
        private readonly GoogleIdTokenVerifier $verifier,
        private readonly LoginLockout $loginLockout,
    ) {}

    /**
     * Verify a Google Sign-In ID token, signing in an existing volunteer or prompting registration.
     */
    public function signIn(GoogleAuthRequest $request): JsonResponse
    {
        $google = $this->verifier->verify((string) $request->validated('id_token'));

        if ($google === null) {
            return response()->json(['message' => 'Invalid or expired Google sign-in token.'], 401);
        }

        $user = User::query()
            ->where('google_id', $google['google_id'])
            ->first()
            ?? User::query()->where('email', $google['email'])->first();

        if (! $user) {
            return response()->json([
                'data' => [
                    'needs_registration' => true,
                    'google_profile' => [
                        'name' => $google['name'],
                        'email' => $google['email'],
                    ],
                ],
                'message' => 'Complete volunteer registration to continue.',
            ], 200);
        }

        if ($rejection = $user->volunteerSignInRejection()) {
            return response()->json(['message' => $rejection['message']], $rejection['status']);
        }

        if ($user->hasGoogleLinked() && ! hash_equals((string) $user->google_id, $google['google_id'])) {
            return response()->json([
                'message' => 'This email is already linked to a different Google account.',
            ], 409);
        }

        $this->loginLockout->clear($user->email);

        $user->forceFill([
            'google_id' => $user->google_id ?: $google['google_id'],
            'email_verified_at' => $user->email_verified_at ?? now(),
            'last_login_at' => now(),
        ])->save();

        $token = $user->createToken('mobile')->plainTextToken;

        ActivityLogger::log(
            $user,
            'login',
            'auth',
            'Volunteer signed in with Google.',
        );

        return response()->json([
            'data' => [
                'needs_registration' => false,
                'token' => $token,
                'user' => new UserResource($user),
            ],
            'message' => 'Logged in with Google.',
        ], 200);
    }

    /**
     * Link a verified Google account to the currently authenticated volunteer.
     */
    public function link(LinkGoogleAccountRequest $request): JsonResponse
    {
        $caller = $request->user();

        if (! $caller instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $google = $this->verifier->verify((string) $request->validated('id_token'));

        if ($google === null) {
            return response()->json(['message' => 'Invalid or expired Google sign-in token.'], 401);
        }

        return DB::transaction(function () use ($caller, $google): JsonResponse {
            $user = User::query()->lockForUpdate()->find($caller->id);

            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if ($user->hasGoogleLinked()) {
                return response()->json([
                    'message' => 'Your account is already linked to a Google account.',
                ], 409);
            }

            if (strtolower(trim($user->email)) !== $google['email']) {
                return response()->json([
                    'message' => 'Google account email must match your registered account email.',
                ], 409);
            }

            $taken = User::query()
                ->where('google_id', $google['google_id'])
                ->where('id', '!=', $user->id)
                ->exists();

            if ($taken) {
                return response()->json([
                    'message' => 'This Google account is already linked to another user.',
                ], 409);
            }

            $user->forceFill([
                'google_id' => $google['google_id'],
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            ActivityLogger::log(
                $user,
                'google_linked',
                'auth',
                "Linked Google account for volunteer #{$user->id}.",
            );

            return response()->json([
                'data' => [
                    'auth_provider' => $user->auth_provider ?: User::AUTH_PROVIDER_LOCAL,
                    'google_linked' => true,
                    'email_verified_at' => $user->email_verified_at?->setTimezone('Asia/Manila')->toIso8601String(),
                ],
                'message' => 'Google account linked.',
            ], 200);
        });
    }
}
