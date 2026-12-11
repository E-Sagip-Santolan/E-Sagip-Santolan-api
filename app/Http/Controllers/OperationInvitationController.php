<?php

namespace App\Http\Controllers;

use App\Http\Resources\OperationResource;
use App\Http\Resources\SignupResource;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OperationInvitationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationInvitationController extends Controller
{
    /**
     * Invite specific recommended volunteers (or auto-match top TOPSIS candidates) to an operation.
     */
    public function invite(Request $request, int $id, OperationInvitationService $invitationService): JsonResponse
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'auto' => ['sometimes', 'boolean'],
            'user_ids' => ['sometimes', 'array', 'min:1', 'max:50'],
            'user_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
        ]);

        $auto = (bool) ($validated['auto'] ?? false);
        /** @var array<int, int> $userIds */
        $userIds = array_values(array_map('intval', (array) ($validated['user_ids'] ?? [])));

        if (! $auto && $userIds === []) {
            throw ValidationException::withMessages([
                'user_ids' => ['Provide at least one volunteer ID in user_ids or set auto to true.'],
            ]);
        }

        $operation = Operation::query()->with('skills')->find($id);

        if (! $operation) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($operation->isArchived()) {
            return response()->json([
                'message' => 'Archived operations cannot invite volunteers.',
            ], 409);
        }

        if ($operation->status !== Operation::STATUS_SCHEDULED || ! $operation->starts_at?->isFuture()) {
            throw ValidationException::withMessages([
                'operation' => ['Volunteers can only be invited to scheduled operations that have not started.'],
            ]);
        }

        $invitedIds = [];

        if ($userIds !== []) {
            $invitedIds = array_merge($invitedIds, $invitationService->inviteUsers($operation, $userIds, $admin));
        }

        if ($auto) {
            $invitedIds = array_merge(
                $invitedIds,
                $invitationService->autoInviteTopMatches($operation, $admin, false),
            );
        }

        $invitedIds = array_values(array_unique($invitedIds));

        return response()->json([
            'data' => [
                'operation_id' => $operation->id,
                'invited_count' => count($invitedIds),
                'invited_user_ids' => $invitedIds,
            ],
            'message' => count($invitedIds) > 0
                ? 'Volunteers invited and notified.'
                : 'No additional eligible volunteers were invited.',
        ], 200);
    }

    /**
     * List pending skill-matched operation assignments/invitations for the authenticated volunteer.
     */
    public function myInvitations(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $operations = Operation::query()
            ->whereNull('operations.archived_at')
            ->where('operations.status', Operation::STATUS_SCHEDULED)
            ->where('operations.starts_at', '>', now())
            ->whereHas('signups', function (Builder $signups) use ($user) {
                $signups->where('user_id', $user->id)
                    ->where('status', Signup::STATUS_INVITED);
            })
            ->with([
                'skills',
                'signups' => fn ($q) => $q->where('user_id', $user->id)->where('status', Signup::STATUS_INVITED),
            ])
            ->withCount(['activeSignups as signed_up_count'])
            ->withExists([
                'activeSignups as is_signed_up' => fn (Builder $signups) => $signups->where('user_id', $user->id),
            ])
            ->orderBy('operations.starts_at')
            ->orderBy('operations.id')
            ->get();

        $data = $operations->map(static function (Operation $operation) use ($request): array {
            $base = (new OperationResource($operation))->toArray($request);
            /** @var Signup|null $invitation */
            $invitation = $operation->signups->first();

            return array_merge($base, [
                'safety_reminder' => $operation->safety_reminder,
                'safety_reminder_version' => $operation->safety_reminder_version,
                'invitation_status' => Signup::STATUS_INVITED,
                'invited_at' => $invitation?->created_at?->setTimezone('Asia/Manila')->toIso8601String(),
            ]);
        })->values();

        return response()->json([
            'data' => $data,
            'message' => 'OK',
        ], 200);
    }

    /**
     * Accept a pending operation invitation after acknowledging the mandatory safety reminder.
     */
    public function accept(Request $request, int $id): JsonResponse
    {
        $authenticatedUser = $request->user();

        if (! $authenticatedUser instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'safety_acknowledged' => ['required', 'boolean', 'accepted'],
            'reminder_version' => ['sometimes', 'string', 'max:255'],
        ]);

        return DB::transaction(function () use ($authenticatedUser, $validated, $id): JsonResponse {
            $user = User::query()->lockForUpdate()->find($authenticatedUser->id);

            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation || $operation->isArchived()) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            $signup = $operation->signups()->where('user_id', $user->id)->lockForUpdate()->first();

            if (! $signup) {
                return response()->json(['message' => 'No pending invitation found for this operation.'], 404);
            }

            if ($signup->status === Signup::STATUS_SIGNED_UP) {
                return response()->json(['message' => 'You have already accepted this operation.'], 409);
            }

            if ($signup->status !== Signup::STATUS_INVITED) {
                return response()->json(['message' => 'No pending invitation found for this operation.'], 404);
            }

            if ($operation->status !== Operation::STATUS_SCHEDULED || ! $operation->starts_at?->isFuture()) {
                throw ValidationException::withMessages([
                    'operation' => ['Only scheduled operations that have not started can be accepted.'],
                ]);
            }

            if (isset($validated['reminder_version'])
                && $validated['reminder_version'] !== $operation->safety_reminder_version) {
                throw ValidationException::withMessages([
                    'reminder_version' => ['The safety reminder has changed. Review it before accepting.'],
                ]);
            }

            $now = now()->utc();
            $manilaStart = $operation->starts_at->copy()->setTimezone('Asia/Manila');
            $dayStart = $manilaStart->copy()->startOfDay()->setTimezone(config('app.timezone'));
            $dayEnd = $manilaStart->copy()->addDay()->startOfDay()->setTimezone(config('app.timezone'));

            $hasSameDaySignup = $user->signups()
                ->where('status', Signup::STATUS_SIGNED_UP)
                ->where('operation_id', '!=', $operation->id)
                ->whereHas('operation', function (Builder $operations) use ($dayStart, $dayEnd, $now) {
                    $operations->where('operations.status', Operation::STATUS_SCHEDULED)
                        ->where('operations.ends_at', '>', $now)
                        ->where('operations.starts_at', '>=', $dayStart->toDateTimeString())
                        ->where('operations.starts_at', '<', $dayEnd->toDateTimeString());
                })
                ->whereDoesntHave('attendance', function (Builder $attendance) {
                    $attendance->where('status', Attendance::STATUS_CONFIRMED)
                        ->whereNotNull('checkout_at');
                })
                ->exists();

            if ($hasSameDaySignup) {
                throw ValidationException::withMessages([
                    'operation' => ['You already have an active sign-up for another operation on this day.'],
                ]);
            }

            if ($operation->activeSignups()->count() >= $operation->volunteer_slots) {
                throw ValidationException::withMessages([
                    'operation' => ['This operation is full.'],
                ]);
            }

            $signup->update([
                'status' => Signup::STATUS_SIGNED_UP,
                'created_at' => now(),
            ]);

            $signup->safetyAcknowledgment()->updateOrCreate(
                ['signup_id' => $signup->id],
                [
                    'reminder_version' => $operation->safety_reminder_version,
                    'acknowledged_at' => now(),
                ],
            );

            $user->syncOperationAvailability();

            ActivityLogger::log(
                $user,
                'invitation_accepted',
                'operations',
                "Accepted invitation for operation #{$operation->id}.",
            );

            return response()->json([
                'data' => new SignupResource($signup->load('safetyAcknowledgment')),
                'message' => 'Operation assignment accepted.',
            ], 200);
        });
    }

    /**
     * Decline a pending operation invitation so the admin can invite another volunteer.
     */
    public function decline(Request $request, int $id): JsonResponse
    {
        $authenticatedUser = $request->user();

        if (! $authenticatedUser instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($authenticatedUser, $id): JsonResponse {
            $operation = Operation::query()->find($id);

            if (! $operation || $operation->isArchived()) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            $signup = $operation->signups()
                ->where('user_id', $authenticatedUser->id)
                ->lockForUpdate()
                ->first();

            if (! $signup || $signup->status !== Signup::STATUS_INVITED) {
                return response()->json(['message' => 'No pending invitation found for this operation.'], 404);
            }

            $signup->update([
                'status' => Signup::STATUS_DECLINED,
            ]);

            ActivityLogger::log(
                $authenticatedUser,
                'invitation_declined',
                'operations',
                "Declined invitation for operation #{$operation->id}.",
            );

            return response()->json([
                'data' => [
                    'operation_id' => $operation->id,
                    'status' => Signup::STATUS_DECLINED,
                ],
                'message' => 'Operation assignment declined.',
            ], 200);
        });
    }
}
