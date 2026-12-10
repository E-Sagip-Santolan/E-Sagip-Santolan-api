<?php

namespace App\Http\Controllers;

use App\Http\Requests\ArchiveVolunteerRequest;
use App\Http\Requests\ListVolunteersRequest;
use App\Http\Requests\RejectVolunteerRequest;
use App\Http\Resources\VolunteerResource;
use App\Mail\VolunteerDecisionMail;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class VolunteerController extends Controller
{
    /**
     * List and filter volunteers for authorized admins (includes contact details).
     */
    public function index(ListVolunteersRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $showDeleted = ! empty($filters['deleted']);
        $showArchived = ! empty($filters['archived']);

        $query = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->with([
                'volunteerProfile:id,user_id,contact_number,address_area,birthdate,is_resident,availability,training,id_document_mime,id_document_size,id_document_uploaded_at',
                'skills',
            ]);

        if ($showDeleted) {
            $query->whereNotNull('deleted_at')
                ->whereNull('anonymized_at')
                ->orderByDesc('deleted_at')
                ->orderByDesc('id');
        } elseif ($showArchived) {
            $query->whereNull('deleted_at')
                ->whereNotNull('archived_at')
                ->orderByDesc('archived_at')
                ->orderByDesc('id');
        } else {
            $query->whereNull('deleted_at')
                ->whereNull('archived_at');
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['skill'])) {
            $query->whereHas('skills', fn ($q) => $q->where('skills.id', $filters['skill']));
        }

        if (! empty($filters['availability'])) {
            $query->whereHas('volunteerProfile', fn ($q) => $q->where('availability', $filters['availability']));
        }

        if (! empty($filters['address_area'])) {
            $area = '%'.strtolower(trim($filters['address_area'])).'%';
            $query->whereHas('volunteerProfile', fn ($q) => $q->whereRaw('LOWER(address_area) LIKE ?', [$area]));
        }

        if (! empty($filters['search'])) {
            $term = '%'.strtolower(trim($filters['search'])).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term])
                    ->orWhereHas('volunteerProfile', fn ($p) => $p->whereRaw('LOWER(contact_number) LIKE ?', [$term]));
            });
        }

        if (! $showDeleted && ! $showArchived) {
            $this->applyPriorityOrder($query);
        }

        $perPage = (int) ($filters['per_page'] ?? 15);
        $volunteers = $query->paginate($perPage);

        return response()->json([
            'data' => VolunteerResource::collection($volunteers->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $volunteers->currentPage(),
                'per_page' => $volunteers->perPage(),
                'total' => $volunteers->total(),
                'last_page' => $volunteers->lastPage(),
            ],
        ], 200);
    }

    /**
     * Sort volunteers by priority: pending (oldest waiting first), then approved (newest first), then rejected (newest first).
     */
    private function applyPriorityOrder(Builder $query): void
    {
        $query
            ->orderByRaw(
                'CASE
                    WHEN users.status = ? THEN 1
                    WHEN users.status = ? THEN 2
                    ELSE 3
                END ASC',
                [User::STATUS_PENDING, User::STATUS_APPROVED],
            )
            ->orderByRaw(
                'CASE WHEN users.status = ? THEN users.created_at END ASC',
                [User::STATUS_PENDING],
            )
            ->orderByRaw(
                'CASE WHEN users.status != ? THEN users.created_at END DESC',
                [User::STATUS_PENDING],
            )
            ->orderByRaw(
                'CASE WHEN users.status = ? THEN users.id END ASC',
                [User::STATUS_PENDING],
            )
            ->orderByDesc('users.id');
    }

    /**
     * Return volunteer counts grouped by approval status.
     */
    public function summary(): JsonResponse
    {
        $counts = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->whereNull('deleted_at')
            ->whereNull('archived_at')
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $pending = (int) ($counts[User::STATUS_PENDING] ?? 0);
        $approved = (int) ($counts[User::STATUS_APPROVED] ?? 0);
        $rejected = (int) ($counts[User::STATUS_REJECTED] ?? 0);

        return response()->json([
            'data' => [
                'total' => $pending + $approved + $rejected,
                'pending' => $pending,
                'approved' => $approved,
                'rejected' => $rejected,
            ],
            'message' => 'OK',
        ], 200);
    }

    /**
     * Approve a pending volunteer and record the action in activity_logs.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $approvedVolunteer = null;

        $response = DB::transaction(function () use ($request, $id, &$approvedVolunteer): JsonResponse {
            $volunteer = $this->findActionablePendingVolunteer($id, 'approved', 'Only pending volunteers can be approved.');

            if ($volunteer instanceof JsonResponse) {
                return $volunteer;
            }

            $volunteer->update([
                'status' => User::STATUS_APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => null,
                'rejection_reasons' => null,
            ]);

            UserNotification::create([
                'user_id' => $volunteer->id,
                'type' => UserNotification::TYPE_VOLUNTEER_APPROVED,
                'title' => 'Volunteer Application Approved',
                'body' => 'Your Barangay Santolan E-Sagip volunteer account has been verified and approved. You can now browse and join recovery operations.',
                'bullets' => [],
                'created_at' => now(),
            ]);

            ActivityLogger::log(
                $request->user(),
                'volunteer_approved',
                'volunteers',
                "Approved volunteer #{$volunteer->id} ({$volunteer->email}).",
            );

            $volunteer->refresh()->load(['volunteerProfile', 'skills']);
            $approvedVolunteer = $volunteer;

            return response()->json([
                'data' => new VolunteerResource($volunteer),
                'message' => 'Volunteer approved.',
            ], 200);
        });

        if ($approvedVolunteer instanceof User) {
            try {
                Mail::to($approvedVolunteer->email)->send(new VolunteerDecisionMail($approvedVolunteer, User::STATUS_APPROVED));
            } catch (Throwable $e) {
                Log::warning('Volunteer approval email failed to send.', [
                    'volunteer_id' => $approvedVolunteer->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $response;
    }

    /**
     * Reject a pending volunteer (with optional bullet reasons), notify them, and log the action.
     */
    public function reject(RejectVolunteerRequest $request, int $id): JsonResponse
    {
        $rawReason = $request->validated('reason');
        $rawReason = is_string($rawReason) && trim($rawReason) !== '' ? trim($rawReason) : null;

        $bullets = collect((array) $request->validated('reasons', []))
            ->filter(static fn (mixed $item): bool => is_string($item) && trim($item) !== '')
            ->map(static fn (string $item): string => trim($item))
            ->values()
            ->all();

        if ($rawReason !== null && ! in_array($rawReason, $bullets, true)) {
            $bullets[] = $rawReason;
        }

        $reasonSummary = $rawReason ?? ($bullets !== [] ? Str::limit(implode('; ', $bullets), 255, '') : null);
        $rejectedVolunteer = null;

        $response = DB::transaction(function () use ($request, $id, $reasonSummary, $bullets, &$rejectedVolunteer): JsonResponse {
            $volunteer = $this->findActionablePendingVolunteer($id, 'rejected', 'Only pending volunteers can be rejected.');

            if ($volunteer instanceof JsonResponse) {
                return $volunteer;
            }

            $volunteer->update([
                'status' => User::STATUS_REJECTED,
                'rejection_reason' => $reasonSummary,
                'rejection_reasons' => $bullets !== [] ? $bullets : null,
            ]);

            UserNotification::create([
                'user_id' => $volunteer->id,
                'type' => UserNotification::TYPE_VOLUNTEER_REJECTED,
                'title' => 'Volunteer Application Needs Updates',
                'body' => 'Your registration was not approved yet. Please review the items below, update your details, and resubmit in the app.',
                'bullets' => $bullets,
                'created_at' => now(),
            ]);

            $details = "Rejected volunteer #{$volunteer->id} ({$volunteer->email}).";
            if ($reasonSummary !== null) {
                $details .= " Reason: {$reasonSummary}";
            }

            ActivityLogger::log(
                $request->user(),
                'volunteer_rejected',
                'volunteers',
                $details,
            );

            $volunteer->refresh()->load(['volunteerProfile', 'skills']);
            $rejectedVolunteer = $volunteer;

            return response()->json([
                'data' => new VolunteerResource($volunteer),
                'message' => 'Volunteer rejected.',
            ], 200);
        });

        if ($rejectedVolunteer instanceof User) {
            try {
                Mail::to($rejectedVolunteer->email)->send(new VolunteerDecisionMail($rejectedVolunteer, User::STATUS_REJECTED, $bullets));
            } catch (Throwable $e) {
                Log::warning('Volunteer rejection email failed to send.', [
                    'volunteer_id' => $rejectedVolunteer->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $response;
    }

    /**
     * Archive a volunteer account, revoke active tokens, and log the action.
     */
    public function archive(ArchiveVolunteerRequest $request, int $id): JsonResponse
    {
        $reason = $request->validated('reason');
        $reason = is_string($reason) && trim($reason) !== '' ? trim($reason) : 'admin_archived';

        return DB::transaction(function () use ($request, $id, $reason): JsonResponse {
            $volunteer = User::query()
                ->where('role', User::ROLE_VOLUNTEER)
                ->lockForUpdate()
                ->find($id);

            if (! $volunteer) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($volunteer->deleted_at !== null) {
                return response()->json(['message' => 'Soft-deleted volunteers cannot be archived.'], 409);
            }

            if ($volunteer->isArchived()) {
                return response()->json(['message' => 'Volunteer is already archived.'], 409);
            }

            $volunteer->forceFill([
                'archived_at' => now(),
                'archive_reason' => $reason,
                'is_active' => false,
            ])->save();

            $volunteer->tokens()->delete();

            ActivityLogger::log(
                $request->user(),
                'volunteer_archived',
                'volunteers',
                "Archived volunteer #{$volunteer->id} ({$volunteer->email}). Reason: {$reason}",
            );

            $volunteer->load(['volunteerProfile', 'skills']);

            return response()->json([
                'data' => new VolunteerResource($volunteer),
                'message' => 'Volunteer archived.',
            ], 200);
        });
    }

    /**
     * Reactivate an archived volunteer account and refresh last_login_at.
     */
    public function reactivate(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $volunteer = User::query()
                ->where('role', User::ROLE_VOLUNTEER)
                ->lockForUpdate()
                ->find($id);

            if (! $volunteer) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($volunteer->deleted_at !== null) {
                return response()->json(['message' => 'Soft-deleted volunteers cannot be reactivated here.'], 409);
            }

            if (! $volunteer->isArchived()) {
                return response()->json(['message' => 'Volunteer is not archived.'], 409);
            }

            $volunteer->forceFill([
                'archived_at' => null,
                'archive_reason' => null,
                'is_active' => true,
                'last_login_at' => now(),
            ])->save();

            // Recompute availability in case scheduled operations ended while the volunteer was archived.
            $volunteer->syncOperationAvailability();

            ActivityLogger::log(
                $request->user(),
                'volunteer_reactivated',
                'volunteers',
                "Reactivated volunteer #{$volunteer->id} ({$volunteer->email}).",
            );

            $volunteer->load(['volunteerProfile', 'skills']);

            return response()->json([
                'data' => new VolunteerResource($volunteer),
                'message' => 'Volunteer reactivated.',
            ], 200);
        });
    }

    /**
     * Restore a soft-deleted volunteer within the 60-day recovery window.
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $volunteer = User::query()
                ->where('role', User::ROLE_VOLUNTEER)
                ->lockForUpdate()
                ->find($id);

            if (! $volunteer) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($volunteer->isAnonymized()) {
                return response()->json([
                    'message' => 'Anonymized volunteer accounts cannot be restored.',
                ], 409);
            }

            if (! $volunteer->isSoftDeleted()) {
                return response()->json([
                    'message' => 'Volunteer account is not soft-deleted.',
                ], 409);
            }

            if (! $volunteer->canBeRestored()) {
                return response()->json([
                    'message' => 'The 60-day recovery window has expired for this account.',
                ], 409);
            }

            $volunteer->forceFill([
                'deleted_at' => null,
                'deletion_requested_at' => null,
                'archived_at' => null,
                'archive_reason' => null,
                'is_active' => true,
                'last_login_at' => now(),
            ])->save();

            // Recompute availability in case scheduled operations ended while the volunteer was deactivated.
            $volunteer->syncOperationAvailability();

            ActivityLogger::log(
                $request->user(),
                'volunteer_restored',
                'volunteers',
                "Restored soft-deleted volunteer #{$volunteer->id} ({$volunteer->email}).",
            );

            $volunteer->load(['volunteerProfile', 'skills']);

            return response()->json([
                'data' => new VolunteerResource($volunteer),
                'message' => 'Volunteer account restored.',
            ], 200);
        });
    }

    /**
     * Stream a volunteer's private valid ID image to authorized admins and log the access.
     */
    public function idDocument(Request $request, int $id): Response|JsonResponse
    {
        $volunteer = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->with('volunteerProfile')
            ->find($id);

        $profile = $volunteer?->volunteerProfile;

        if (! $volunteer || ! $profile || empty($profile->id_document_data)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $binary = $profile->decodeIdDocumentBinary();

        if ($binary === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        // Regular admins lose ID image access 30 days after approval/rejection; only Superadmin retains access.
        $caller = $request->user();
        if ($caller instanceof User && $caller->role === User::ROLE_ADMIN) {
            $decisionAt = match ($volunteer->status) {
                User::STATUS_APPROVED => $volunteer->approved_at ?? $volunteer->updated_at,
                User::STATUS_REJECTED => $volunteer->updated_at,
                default => null,
            };

            if ($decisionAt !== null && $decisionAt->lte(now()->subDays(30))) {
                return response()->json([
                    'message' => 'This ID document is past the 30-day administrative review window; only the Superadmin can view archived ID records.',
                ], 403);
            }
        }

        ActivityLogger::log(
            $request->user(),
            'volunteer_id_viewed',
            'volunteers',
            "Viewed valid ID for volunteer #{$volunteer->id} ({$volunteer->email}).",
        );

        return response($binary, 200, [
            'Content-Type' => $profile->id_document_mime ?: 'image/jpeg',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Stream a volunteer's private selfie photo for side-by-side ID comparison.
     */
    public function selfie(Request $request, int $id): Response|JsonResponse
    {
        $volunteer = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->with('volunteerProfile')
            ->find($id);

        $profile = $volunteer?->volunteerProfile;

        if (! $volunteer || ! $profile || empty($profile->selfie_data)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $binary = $profile->decodeSelfieBinary();

        if ($binary === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $caller = $request->user();
        if ($caller instanceof User && $caller->role === User::ROLE_ADMIN) {
            $decisionAt = match ($volunteer->status) {
                User::STATUS_APPROVED => $volunteer->approved_at ?? $volunteer->updated_at,
                User::STATUS_REJECTED => $volunteer->updated_at,
                default => null,
            };

            if ($decisionAt !== null && $decisionAt->lte(now()->subDays(30))) {
                return response()->json([
                    'message' => 'This selfie photo is past the 30-day administrative review window; only the Superadmin can view archived identity photos.',
                ], 403);
            }
        }

        ActivityLogger::log(
            $request->user(),
            'volunteer_selfie_viewed',
            'volunteers',
            "Viewed selfie photo for volunteer #{$volunteer->id} ({$volunteer->email}).",
        );

        return response($binary, 200, [
            'Content-Type' => $profile->selfie_mime ?: 'image/jpeg',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Lock and verify that a volunteer exists, is active/unarchived/not deleted, and is pending.
     */
    private function findActionablePendingVolunteer(int $id, string $actionVerb, string $nonPendingMessage): User|JsonResponse
    {
        $volunteer = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->lockForUpdate()
            ->find($id);

        if (! $volunteer) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($volunteer->isSoftDeleted()) {
            return response()->json([
                'message' => "Soft-deleted volunteers cannot be {$actionVerb}.",
            ], 409);
        }

        if ($volunteer->isArchived()) {
            return response()->json([
                'message' => "Archived volunteers cannot be {$actionVerb}.",
            ], 409);
        }

        if ($volunteer->status !== User::STATUS_PENDING) {
            return response()->json([
                'message' => $nonPendingMessage,
                'errors' => ['status' => ["Volunteer is already {$volunteer->status}."]],
            ], 422);
        }

        return $volunteer;
    }
}
