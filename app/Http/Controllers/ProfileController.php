<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\DeactivateAccountRequest;
use App\Http\Requests\ResubmitRegistrationRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\MeResource;
use App\Models\ActivityLog;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Models\VolunteerProfile;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProfileController extends Controller
{
    /**
     * Return the authenticated user's profile.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(['volunteerProfile', 'skills', 'adminPermissions']);

        return response()->json([
            'data' => new MeResource($user),
            'message' => 'OK',
        ], 200);
    }

    /**
     * Update only the submitted fields on the authenticated user's own profile.
     */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        DB::transaction(function () use ($user, $data) {
            $nameUpdates = User::resolveNameAttributes($data, $user);
            if ($nameUpdates !== []) {
                $user->update($nameUpdates);
            }

            if ($user->isVolunteer() && $user->volunteerProfile) {
                $profileFields = array_intersect_key($data, array_flip([
                    'contact_number',
                    'address_area',
                    'availability',
                    'training',
                ]));

                if (isset($profileFields['contact_number'])) {
                    $profileFields['contact_number'] = trim($profileFields['contact_number']);
                }

                if (isset($profileFields['address_area'])) {
                    $profileFields['address_area'] = trim($profileFields['address_area']);
                }

                if ($profileFields !== []) {
                    $user->volunteerProfile->update($profileFields);
                }

                if (array_key_exists('skills', $data)) {
                    $user->skills()->sync($data['skills']);
                }
            }
        });

        $user->refresh()->load(['volunteerProfile', 'skills', 'adminPermissions']);

        return response()->json([
            'data' => new MeResource($user),
            'message' => 'Profile updated.',
        ], 200);
    }

    /**
     * Allow a rejected volunteer to update their details/ID and resubmit for approval.
     */
    public function resubmit(ResubmitRegistrationRequest $request): JsonResponse
    {
        $caller = $request->user();

        if (! $caller instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();
        $idFile = $request->file('valid_id');
        $selfieFile = $request->file('selfie');

        $response = DB::transaction(function () use ($request, $caller, $data, $idFile, $selfieFile): ?JsonResponse {
            $user = User::query()->lockForUpdate()->find($caller->id);

            if (! $user || $user->status !== User::STATUS_REJECTED) {
                return response()->json([
                    'message' => 'Only rejected registrations can be resubmitted.',
                ], 409);
            }

            $userUpdates = array_merge([
                'status' => User::STATUS_PENDING,
                'rejection_reason' => null,
                'rejection_reasons' => null,
                'approved_at' => null,
            ], User::resolveNameAttributes($data, $user));

            $user->update($userUpdates);

            $profileFields = array_intersect_key($data, array_flip([
                'contact_number',
                'address_area',
                'birthdate',
                'availability',
                'training',
            ]));

            if (isset($profileFields['contact_number'])) {
                $profileFields['contact_number'] = trim($profileFields['contact_number']);
            }

            if (isset($profileFields['address_area'])) {
                $profileFields['address_area'] = trim($profileFields['address_area']);
            }

            if (array_key_exists('is_resident', $data)) {
                $profileFields['is_resident'] = (bool) $data['is_resident'];
            }

            if ($idFile !== null) {
                $profileFields['id_document_data'] = VolunteerProfile::encryptDocumentBinary($idFile->get());
                $profileFields['id_document_mime'] = $idFile->getMimeType() ?: 'image/jpeg';
                $profileFields['id_document_size'] = (int) $idFile->getSize();
                $profileFields['id_document_uploaded_at'] = now();
            }

            if ($selfieFile !== null) {
                $profileFields['selfie_data'] = VolunteerProfile::encryptDocumentBinary($selfieFile->get());
                $profileFields['selfie_mime'] = $selfieFile->getMimeType() ?: 'image/jpeg';
                $profileFields['selfie_size'] = (int) $selfieFile->getSize();
                $profileFields['selfie_uploaded_at'] = now();
            }

            if ($user->volunteerProfile) {
                if ($profileFields !== []) {
                    $user->volunteerProfile->update($profileFields);
                }
            } elseif ($profileFields !== []) {
                $user->volunteerProfile()->create(array_merge([
                    'is_resident' => true,
                    'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
                ], $profileFields));
            }

            if (array_key_exists('skills', $data)) {
                $user->skills()->sync($data['skills']);
            }

            ActivityLog::record(
                $user->id,
                'registration_resubmitted',
                'Volunteers',
                "Volunteer #{$user->id} resubmitted registration.",
                $request->ip(),
            );

            return null;
        });

        if ($response instanceof JsonResponse) {
            return $response;
        }

        $caller->refresh()->load(['volunteerProfile', 'skills', 'adminPermissions']);

        return response()->json([
            'data' => new MeResource($caller),
            'message' => 'Registration resubmitted. Waiting for admin approval.',
        ], 200);
    }

    /**
     * Soft-delete a volunteer's own account (60-day recovery window before RA 10173 anonymization).
     */
    public function deactivate(DeactivateAccountRequest $request): JsonResponse
    {
        $caller = $request->user();

        if (! $caller instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($request, $caller): JsonResponse {
            $user = User::query()->lockForUpdate()->find($caller->id);

            if (! $user || $user->isSoftDeleted()) {
                return response()->json([
                    'message' => 'Account is already scheduled for deletion.',
                ], 409);
            }

            $now = now();

            // Free any future scheduled operation slots held by this volunteer.
            $cancelledFutureSignups = $user->signups()
                ->where('status', Signup::STATUS_SIGNED_UP)
                ->whereHas('operation', function ($query) use ($now) {
                    $query->where('status', Operation::STATUS_SCHEDULED)
                        ->where('starts_at', '>', $now);
                })
                ->update(['status' => Signup::STATUS_CANCELLED]);

            $user->forceFill([
                'is_active' => false,
                'deleted_at' => $now,
                'deletion_requested_at' => $now,
            ])->save();

            $user->syncOperationAvailability();
            $user->tokens()->delete();

            ActivityLog::record(
                $user->id,
                'account_deletion_requested',
                'volunteers',
                "Volunteer #{$user->id} requested account deactivation/deletion (60-day recovery window).",
                $request->ip(),
            );

            return response()->json([
                'data' => [
                    'id' => $user->id,
                    'deleted_at' => $now->toIso8601String(),
                    'recovery_deadline' => $now->copy()->addDays(User::SOFT_DELETE_RECOVERY_DAYS)->toIso8601String(),
                    'cancelled_future_signups' => (int) $cancelledFutureSignups,
                ],
                'message' => 'Account deactivated. You have 60 days to request recovery from BDRRMC before personal data is permanently anonymized.',
            ], 200);
        });
    }

    /**
     * Update the authenticated user's password, clear must_change_password, and revoke other device tokens.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $currentTokenId = $user->currentAccessToken()?->id;

        DB::transaction(function () use ($user, $request, $currentTokenId): void {
            $user->forceFill([
                'password' => $request->validated('password'),
                'must_change_password' => false,
            ])->save();

            // Revoke sessions on other devices while keeping the caller's active session intact.
            $tokensQuery = $user->tokens();

            if ($currentTokenId !== null) {
                $tokensQuery->whereKeyNot($currentTokenId);
            }

            $tokensQuery->delete();

            ActivityLogger::log(
                $user,
                'password_changed',
                'auth',
                "User #{$user->id} updated their password.",
            );
        });

        return response()->json([
            'data' => [
                'must_change_password' => false,
            ],
            'message' => 'Password updated successfully.',
        ], 200);
    }
}
