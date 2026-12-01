<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResubmitRegistrationRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\MeResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\VolunteerProfile;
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
            if (array_key_exists('name', $data)) {
                $user->update(['name' => trim($data['name'])]);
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

        $response = DB::transaction(function () use ($request, $caller, $data, $idFile): ?JsonResponse {
            $user = User::query()->lockForUpdate()->find($caller->id);

            if (! $user || $user->status !== User::STATUS_REJECTED) {
                return response()->json([
                    'message' => 'Only rejected registrations can be resubmitted.',
                ], 409);
            }

            $userUpdates = [
                'status' => User::STATUS_PENDING,
                'rejection_reason' => null,
                'approved_at' => null,
            ];

            if (array_key_exists('name', $data)) {
                $userUpdates['name'] = trim($data['name']);
            }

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
                $profileFields['id_document_data'] = base64_encode($idFile->get());
                $profileFields['id_document_mime'] = $idFile->getMimeType() ?: 'image/jpeg';
                $profileFields['id_document_size'] = (int) $idFile->getSize();
                $profileFields['id_document_uploaded_at'] = now();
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
}
