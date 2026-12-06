<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckEmailRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\VolunteerProfile;
use App\Services\ActivityLogger;
use App\Services\LoginLockout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(
        private readonly LoginLockout $loginLockout,
    ) {}
    /**
     * Check whether an email address is available during registration step 1.
     */
    public function checkEmail(CheckEmailRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        // Case-insensitive lookup so mixed-case duplicates are caught early.
        $exists = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->exists();

        return response()->json([
            'data' => [
                'available' => ! $exists,
            ],
            'message' => $exists ? 'This email is already used.' : 'Email is available.',
        ], 200);
    }

    /**
     * Register a new volunteer with status "pending" and return a Sanctum token.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $idFile = $request->file('valid_id');
        $idDocumentData = VolunteerProfile::encryptDocumentBinary($idFile->get());
        $idDocumentMime = $idFile->getMimeType() ?: 'image/jpeg';
        $idDocumentSize = (int) $idFile->getSize();

        $user = DB::transaction(function () use ($data, $idDocumentData, $idDocumentMime, $idDocumentSize) {
            // Always force volunteer + pending on public sign-up.
            $user = User::create([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'password' => $data['password'],
                'role' => User::ROLE_VOLUNTEER,
                'status' => User::STATUS_PENDING,
                'is_active' => true,
                'last_login_at' => now(),
            ]);

            $user->volunteerProfile()->create([
                'contact_number' => trim($data['contact_number']),
                'address_area' => trim($data['address_area']),
                'birthdate' => $data['birthdate'],
                'is_resident' => true,
                'availability' => $data['availability'] ?? VolunteerProfile::AVAILABILITY_AVAILABLE,
                'training' => $data['training'] ?? null,
                'id_document_data' => $idDocumentData,
                'id_document_mime' => $idDocumentMime,
                'id_document_size' => $idDocumentSize,
                'id_document_uploaded_at' => now(),
            ]);

            if (! empty($data['skills'])) {
                $user->skills()->sync($data['skills']);
            }

            $user->consentRecords()->create([
                'policy_version' => $data['policy_version'] ?? '1.0',
                'accepted_at' => now(),
            ]);

            return $user;
        });

        $token = $user->createToken('mobile')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => new UserResource($user),
            ],
            'message' => 'Registration received. Waiting for admin approval.',
        ], 201);
    }

    /**
     * Authenticate a volunteer for the mobile app and log the sign-in with IP.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $email = strtolower(trim($credentials['email']));

        if (($retryAfter = $this->loginLockout->secondsRemaining($email)) > 0) {
            return $this->lockoutResponse($retryAfter);
        }

        $user = $this->attemptCredentials($credentials);

        if (! $user) {
            $this->recordFailedLoginAttempt($request, $email);

            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        if (! $user->isVolunteer()) {
            return response()->json(['message' => 'Please use the admin portal to log in.'], 403);
        }

        if ($user->isAnonymized()) {
            return response()->json(['message' => 'This account has been permanently deleted.'], 403);
        }

        if ($user->isSoftDeleted()) {
            return response()->json([
                'message' => 'This account is scheduled for deletion. Please contact BDRRMC within 60 days to restore it.',
            ], 403);
        }

        if ($user->isArchived()) {
            return response()->json(['message' => 'This account is archived. Please contact BDRRMC to reactivate.'], 403);
        }

        if (! $user->is_active) {
            return response()->json(['message' => 'This account is disabled.'], 403);
        }

        return $this->issueLoginResponse($request, $user, 'mobile', 'login', 'Volunteer signed in.');
    }

    /**
     * Authenticate an admin or superadmin for the web portal and log the sign-in with IP.
     */
    public function adminLogin(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $email = strtolower(trim($credentials['email']));

        if (($retryAfter = $this->loginLockout->secondsRemaining($email)) > 0) {
            return $this->lockoutResponse($retryAfter);
        }

        $user = $this->attemptCredentials($credentials);

        if (! $user) {
            ActivityLogger::log(
                null,
                'admin_login_failed',
                'auth',
                "Failed admin sign-in attempt for {$email}.",
            );

            $this->recordFailedLoginAttempt($request, $email);

            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        if (! $user->isAdmin(includeSuperadmin: true) || ! $user->is_active) {
            ActivityLogger::log(
                $user,
                'admin_login_failed',
                'auth',
                "Failed admin sign-in attempt for {$email}.",
            );

            return response()->json(['message' => 'This account has no access to the admin portal.'], 403);
        }

        $user->load('adminPermissions');

        return $this->issueLoginResponse($request, $user, 'admin-portal', 'admin_login', 'Admin signed in.');
    }

    /**
     * Look up the user by email and verify their password.
     *
     * @param  array<string, string>  $credentials
     */
    private function attemptCredentials(array $credentials): ?User
    {
        $user = User::where('email', strtolower(trim($credentials['email'])))->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return null;
        }

        return $user;
    }

    /**
     * Issue a Sanctum token, record the sign-in in activity_logs, and return the JSON response.
     */
    private function issueLoginResponse(
        LoginRequest $request,
        User $user,
        string $tokenName,
        string $action,
        string $details,
    ): JsonResponse {
        $this->loginLockout->clear($user->email);
        $user->forceFill(['last_login_at' => now()])->save();

        $token = $user->createToken($tokenName)->plainTextToken;

        ActivityLogger::log(
            $user,
            $action,
            'auth',
            $details,
        );

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => new UserResource($user),
            ],
            'message' => 'Logged in.',
        ], 200);
    }

    /**
     * Record a failed sign-in attempt and write a login_locked audit row when threshold is reached.
     */
    private function recordFailedLoginAttempt(Request $request, string $email): void
    {
        if (! $this->loginLockout->recordFailure($email)) {
            return;
        }

        $targetUserId = User::query()->where('email', $email)->value('id');
        $minutes = $this->loginLockout->lockoutMinutes();

        ActivityLog::record(
            $targetUserId !== null ? (int) $targetUserId : null,
            'login_locked',
            'auth',
            "Account temporarily locked for {$minutes} minute(s) after repeated failed sign-in attempts ({$email}).",
            $request->ip(),
        );
    }

    private function lockoutResponse(int $retryAfterSeconds): JsonResponse
    {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        return response()->json([
            'message' => "Too many failed sign-in attempts. Please try again in {$minutes} minute(s).",
        ], 429)->header('Retry-After', (string) $retryAfterSeconds);
    }

    /**
     * Revoke only the Sanctum token used in the current request.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'data' => null,
            'message' => 'Logged out.',
        ], 200);
    }

    /**
     * Revoke all active Sanctum tokens for the authenticated user across every device.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $revokedCount = (int) $user->tokens()->delete();

        ActivityLogger::log(
            $user,
            'logout_all',
            'auth',
            "Signed out from all devices ({$revokedCount} session(s) revoked).",
        );

        return response()->json([
            'data' => [
                'revoked_tokens' => $revokedCount,
            ],
            'message' => 'Logged out from all devices.',
        ], 200);
    }
}
