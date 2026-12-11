<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOperationRequest;
use App\Http\Requests\UpdateOperationRequest;
use App\Http\Requests\ListOperationsRequest;
use App\Http\Requests\ListOperationSignupsRequest;
use App\Http\Requests\ScanPaperOperationRequest;
use App\Http\Requests\SignUpForOperationRequest;
use App\Http\Resources\OperationDetailResource;
use App\Http\Resources\OperationResource;
use App\Http\Resources\OperationSignupListResource;
use App\Http\Resources\ScannedOperationDraftResource;
use App\Http\Resources\SignupResource;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OperationInvitationService;
use App\Services\OperationPaperScanner;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OperationController extends Controller
{
    public function scanPaper(ScanPaperOperationRequest $request, OperationPaperScanner $scanner): JsonResponse
    {
        $draft = $scanner->scan($request->file('image'));

        if ($draft === null) {
            return response()->json([
                'message' => 'Could not read the paper form right now. Please try a clearer photo or fill out the form manually.',
            ], 503);
        }

        return response()->json([
            'data' => new ScannedOperationDraftResource($draft),
            'message' => 'Paper form scanned. Review the extracted fields before creating the operation.',
        ], 200);
    }

    public function store(StoreOperationRequest $request, OperationInvitationService $invitationService): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $operation = DB::transaction(function () use ($data, $request, $user): Operation {
            $hazardType = $data['hazard_type'] ?? Operation::HAZARD_FLOOD;
            $defaultCategory = $hazardType === Operation::HAZARD_FIRE
                ? Operation::CATEGORY_POST_FIRE_CLEANUP
                : Operation::CATEGORY_POST_FLOOD_DEBRIS;

            $operation = Operation::create([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'location' => $data['location'],
                'hazard_type' => $hazardType,
                'category' => $data['category'] ?? $defaultCategory,
                'zone_code' => $data['zone_code'] ?? null,
                'starts_at' => Carbon::parse($data['starts_at'])->utc(),
                'ends_at' => Carbon::parse($data['ends_at'])->utc(),
                'volunteer_slots' => $data['volunteer_slots'],
                'safety_reminder' => trim($data['safety_reminder']),
                'safety_reminder_version' => '1.0',
                'status' => Operation::STATUS_SCHEDULED,
                'checkin_code' => Operation::generateCheckinCode(),
                'created_by' => $user->id,
            ]);

            if (array_key_exists('skills', $data)) {
                $operation->skills()->sync($data['skills']);
            }

            ActivityLog::record(
                $user->id,
                'operation_created',
                'operations',
                "Created operation #{$operation->id}.",
                $request->ip(),
            );

            return $operation;
        });

        $operation->load('skills');

        $shouldAutoInvite = array_key_exists('auto_invite', $data)
            ? (bool) $data['auto_invite']
            : $operation->skills->isNotEmpty();

        $invitedUserIds = $shouldAutoInvite
            ? $invitationService->autoInviteTopMatches($operation, $user)
            : [];

        $operation->loadCount(['activeSignups as signed_up_count']);

        return response()->json([
            'data' => new OperationDetailResource($operation),
            'meta' => [
                'auto_invited_count' => count($invitedUserIds),
                'auto_invited_user_ids' => $invitedUserIds,
            ],
            'message' => 'Operation created.',
        ], 201);
    }

    public function update(UpdateOperationRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($data, $id, $request, $user): JsonResponse {
            $updatedFields = array_keys($data);
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->isArchived()) {
                return response()->json([
                    'message' => 'Archived operations cannot be edited. Unarchive the operation first.',
                ], 409);
            }

            $effectiveStartsAt = array_key_exists('starts_at', $data)
                ? Carbon::parse($data['starts_at'])->utc()
                : $operation->starts_at->copy();
            $effectiveEndsAt = array_key_exists('ends_at', $data)
                ? Carbon::parse($data['ends_at'])->utc()
                : $operation->ends_at->copy();

            if (array_key_exists('starts_at', $data)
                && ! $effectiveStartsAt->equalTo($operation->starts_at)
                && ! $effectiveStartsAt->isFuture()) {
                throw ValidationException::withMessages([
                    'starts_at' => ['Operation start date and time cannot be in the past.'],
                ]);
            }

            if (! $effectiveEndsAt->greaterThan($effectiveStartsAt)) {
                throw ValidationException::withMessages([
                    'ends_at' => ['The end time must be after the start time.'],
                ]);
            }

            if (isset($data['volunteer_slots'])
                && (int) $data['volunteer_slots'] < $operation->activeSignups()->count()) {
                throw ValidationException::withMessages([
                    'volunteer_slots' => ['The slot limit cannot be lower than the current sign-up count.'],
                ]);
            }

            if (isset($data['status']) && $operation->status !== Operation::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => ['Only cancelled operations can be returned to scheduled status.'],
                ]);
            }

            $effectiveHazardType = $data['hazard_type'] ?? $operation->hazard_type;
            $effectiveCategory = $data['category'] ?? $operation->category;
            if (! in_array($effectiveCategory, Operation::allowedCategoriesForHazard($effectiveHazardType), true)) {
                throw ValidationException::withMessages([
                    'category' => ['The selected category is invalid for the operation hazard type.'],
                ]);
            }

            if (array_key_exists('starts_at', $data)) {
                $data['starts_at'] = $effectiveStartsAt;
            }

            if (array_key_exists('ends_at', $data)) {
                $data['ends_at'] = $effectiveEndsAt;
            }

            if (array_key_exists('safety_reminder', $data)) {
                $newReminder = trim($data['safety_reminder']);

                if ($newReminder !== trim($operation->safety_reminder)) {
                    $operation->bumpSafetyReminderVersion();
                    $data['safety_reminder'] = $newReminder;
                } else {
                    unset($data['safety_reminder']);
                }
            }

            $skills = $data['skills'] ?? null;
            unset($data['skills']);

            $operation->fill($data);
            $operation->save();

            if ($skills !== null) {
                $operation->skills()->sync($skills);
            }

            ActivityLog::record(
                $user->id,
                'operation_updated',
                'operations',
                'Updated operation #'.$operation->id.' fields: '.implode(', ', $updatedFields).'.',
                $request->ip(),
            );

            $operation->load('skills')->loadCount(['activeSignups as signed_up_count']);

            return response()->json([
                'data' => new OperationDetailResource($operation),
                'message' => 'Operation updated.',
            ], 200);
        });
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->transitionStatus(
            $request,
            $id,
            Operation::STATUS_CANCELLED,
            'operation_cancelled',
            'Operation cancelled.',
        );
    }

    public function complete(Request $request, int $id): JsonResponse
    {
        return $this->transitionStatus(
            $request,
            $id,
            Operation::STATUS_COMPLETED,
            'operation_completed',
            'Operation completed.',
        );
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        return $this->setArchivedState($request, $id, true);
    }

    public function unarchive(Request $request, int $id): JsonResponse
    {
        return $this->setArchivedState($request, $id, false);
    }

    public function regenerateCheckinCode(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($request, $id, $admin): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->status !== Operation::STATUS_SCHEDULED) {
                return response()->json([
                    'message' => 'Check-in code can only be regenerated for scheduled operations.',
                ], 409);
            }

            $operation->checkin_code = Operation::generateCheckinCode();
            $operation->save();

            ActivityLog::record(
                $admin->id,
                'checkin_code_regenerated',
                'Attendance',
                "operation_id={$operation->id}",
                $request->ip(),
            );

            return response()->json([
                'data' => [
                    'operation_id' => $operation->id,
                    'checkin_code' => $operation->checkin_code,
                ],
                'message' => 'Check-in code regenerated.',
            ], 200);
        });
    }

    public function signups(ListOperationSignupsRequest $request, int $id): JsonResponse
    {
        $filters = $request->validated();
        $operation = Operation::query()->find($id);

        if (! $operation) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 15);
        $signups = $operation->activeSignups()
            ->with(['user.volunteerProfile', 'user.skills', 'safetyAcknowledgment'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => OperationSignupListResource::collection($signups->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $signups->currentPage(),
                'per_page' => $signups->perPage(),
                'total' => $signups->total(),
                'last_page' => $signups->lastPage(),
            ],
        ], 200);
    }

    public function removeSignup(Request $request, int $id, int $userId): JsonResponse
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($request, $id, $userId, $admin): JsonResponse {
            $volunteer = User::query()->lockForUpdate()->find($userId);
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation || ! $volunteer) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            $signup = $operation->activeSignups()
                ->where('user_id', $volunteer->id)
                ->first();

            if (! $signup) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if (! $operation->starts_at->isFuture()) {
                throw ValidationException::withMessages([
                    'operation' => ['This operation has already started.'],
                ]);
            }

            $signup->update(['status' => Signup::STATUS_CANCELLED]);
            $volunteer->syncOperationAvailability();

            ActivityLog::record(
                $admin->id,
                'signup_removed',
                'operations',
                "Removed volunteer #{$volunteer->id} from operation #{$operation->id}.",
                $request->ip(),
            );

            return response()->json([
                'data' => [
                    'operation_id' => $operation->id,
                    'user_id' => $volunteer->id,
                    'status' => Signup::STATUS_CANCELLED,
                ],
                'message' => 'Volunteer removed from operation.',
            ], 200);
        });
    }

    public function index(ListOperationsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $user = $request->user();
        $now = now();
        $query = $this->operationQuery($request);

        if ($user instanceof User && $user->isApprovedVolunteer()) {
            if (! empty($filters['archived'])) {
                return response()->json(['message' => 'You do not have access to this action.'], 403);
            }

            $query->whereNull('operations.archived_at')
                ->where('operations.status', Operation::STATUS_SCHEDULED)
                ->where('operations.ends_at', '>', $now);
        } else {
            $showArchived = ! empty($filters['archived']);
            $showArchived
                ? $query->whereNotNull('operations.archived_at')
                : $query->whereNull('operations.archived_at');
        }

        if (isset($filters['status'])) {
            $this->filterByDisplayStatus($query, $filters['status'], $now);
        }

        if (isset($filters['skill'])) {
            $query->whereHas('skills', fn (Builder $skills) => $skills->where('skills.id', $filters['skill']));
        }

        if (isset($filters['hazard_type'])) {
            $query->where('operations.hazard_type', $filters['hazard_type']);
        }

        if (isset($filters['category'])) {
            $query->where('operations.category', $filters['category']);
        }

        if (isset($filters['zone_code'])) {
            $query->where('operations.zone_code', $filters['zone_code']);
        }

        if (isset($filters['search'])) {
            $term = '%'.strtolower(trim($filters['search'])).'%';
            $query->where(function (Builder $operations) use ($term) {
                $operations->whereRaw('LOWER(operations.title) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(operations.description) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(operations.location) LIKE ?', [$term])
                    ->orWhereHas(
                        'skills',
                        fn (Builder $skills) => $skills->whereRaw('LOWER(skills.name) LIKE ?', [$term]),
                    );
            });
        }

        $perPage = (int) ($filters['per_page'] ?? 15);
        $page = (int) ($filters['page'] ?? 1);

        if (! empty($filters['archived'])) {
            $query->orderByDesc('operations.archived_at')
                ->orderByDesc('operations.id');
        } else {
            $this->applyPriorityOrder($query, $now);
        }

        $operations = $query->paginate($perPage, ['operations.*'], 'page', $page);

        return response()->json([
            'data' => OperationResource::collection($operations->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $operations->currentPage(),
                'per_page' => $operations->perPage(),
                'total' => $operations->total(),
                'last_page' => $operations->lastPage(),
            ],
        ], 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $operation = $this->operationQuery($request)->find($id);

        if (! $operation) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $user = $request->user();
        if ($user instanceof User && $user->isApprovedVolunteer() && ! $operation->isVisibleToVolunteers()) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return response()->json([
            'data' => new OperationDetailResource($operation),
            'message' => 'OK',
        ], 200);
    }

    public function signup(SignUpForOperationRequest $request, int $id): JsonResponse
    {
        $authenticatedUser = $request->user();

        if (! $authenticatedUser instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();

        return DB::transaction(function () use ($authenticatedUser, $data, $id): JsonResponse {
            $user = User::query()->lockForUpdate()->find($authenticatedUser->id);

            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if (! $user->isApprovedVolunteer()) {
                return response()->json(['message' => 'You do not have access to this action.'], 403);
            }

            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->status !== Operation::STATUS_SCHEDULED || ! $operation->starts_at->isFuture()) {
                throw ValidationException::withMessages([
                    'operation' => ['Only scheduled operations that have not started can be joined.'],
                ]);
            }

            $existingSignup = $operation->signups()->where('user_id', $user->id)->first();

            if ($existingSignup && $existingSignup->status === Signup::STATUS_SIGNED_UP) {
                throw ValidationException::withMessages([
                    'operation' => ['You have already signed up for this operation.'],
                ]);
            }

            $now = now()->utc();
            $manilaStart = $operation->starts_at->copy()->setTimezone('Asia/Manila');
            $dayStart = $manilaStart->copy()->startOfDay()->setTimezone(config('app.timezone'));
            $dayEnd = $manilaStart->copy()->addDay()->startOfDay()->setTimezone(config('app.timezone'));
            $hasSameDaySignup = $user->signups()
                ->where('status', Signup::STATUS_SIGNED_UP)
                ->whereHas('operation', function (Builder $operations) use ($dayStart, $dayEnd, $now) {
                    $operations->where('operations.status', Operation::STATUS_SCHEDULED)
                        ->where('operations.ends_at', '>', $now)
                        ->where('operations.starts_at', '>=', $dayStart->toDateTimeString())
                        ->where('operations.starts_at', '<', $dayEnd->toDateTimeString());
                })
                // Confirmed check-outs release the volunteer to join another operation on the same day.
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

            if ($data['reminder_version'] !== $operation->safety_reminder_version) {
                throw ValidationException::withMessages([
                    'reminder_version' => ['The safety reminder has changed. Review it before signing up.'],
                ]);
            }

            if ($existingSignup) {
                $existingSignup->update([
                    'status' => Signup::STATUS_SIGNED_UP,
                    'created_at' => now(),
                ]);
                $signup = $existingSignup;
            } else {
                $signup = $operation->signups()->create([
                    'user_id' => $user->id,
                    'status' => Signup::STATUS_SIGNED_UP,
                    'created_at' => now(),
                ]);
            }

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
                'signup_joined',
                'operations',
                "Signed up for operation #{$operation->id}.",
            );

            return response()->json([
                'data' => new SignupResource($signup->load('safetyAcknowledgment')),
                'message' => 'Signed up for operation.',
            ], 201);
        });
    }

    public function cancelSignup(Request $request, int $id): JsonResponse
    {
        $authenticatedUser = $request->user();

        if (! $authenticatedUser instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($authenticatedUser, $id): JsonResponse {
            $user = User::query()->lockForUpdate()->find($authenticatedUser->id);

            if (! $user) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if (! $user->isApprovedVolunteer()) {
                return response()->json(['message' => 'You do not have access to this action.'], 403);
            }

            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            $signup = $operation->activeSignups()
                ->where('user_id', $user->id)
                ->first();

            if (! $signup) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->status === Operation::STATUS_CANCELLED || ! $operation->starts_at->isFuture()) {
                throw ValidationException::withMessages([
                    'operation' => ['This sign-up can no longer be cancelled.'],
                ]);
            }

            $signup->update(['status' => Signup::STATUS_CANCELLED]);
            $user->syncOperationAvailability();

            ActivityLogger::log(
                $user,
                'signup_cancelled',
                'operations',
                "Cancelled sign-up for operation #{$operation->id}.",
            );

            return response()->json([
                'data' => [
                    'operation_id' => $operation->id,
                    'user_id' => $user->id,
                    'status' => Signup::STATUS_CANCELLED,
                ],
                'message' => 'Sign-up cancelled.',
            ], 200);
        });
    }

    public function myTasks(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $operations = Operation::query()
            ->with([
                'skills',
                'activeSignups' => fn ($signups) => $signups
                    ->where('user_id', $user->id)
                    ->with('attendance'),
            ])
            ->withCount(['activeSignups as signed_up_count'])
            ->withExists([
                'activeSignups as is_signed_up' => fn (Builder $signups) => $signups->where('user_id', $user->id),
            ])
            ->whereHas(
                'activeSignups',
                fn (Builder $signups) => $signups->where('user_id', $user->id),
            )
            ->where(function (Builder $query) use ($user) {
                $query->where(function (Builder $active) {
                    $active->where('operations.status', Operation::STATUS_SCHEDULED)
                        ->where('operations.ends_at', '>', now());
                })->orWhere(function (Builder $pendingCheckout) use ($user) {
                    $pendingCheckout->where('operations.status', '!=', Operation::STATUS_CANCELLED)
                        ->whereHas('activeSignups', function (Builder $signups) use ($user) {
                            $signups->where('user_id', $user->id)
                                ->whereHas('attendance', function (Builder $attendance) {
                                    $attendance->where('status', Attendance::STATUS_PENDING)
                                        ->whereNotNull('checkin_at')
                                        ->whereNull('checkout_at');
                                });
                        });
                });
            })
            ->orderBy('operations.starts_at')
            ->orderBy('operations.id')
            ->get();

        return response()->json([
            'data' => OperationResource::collection($operations),
            'message' => 'OK',
        ], 200);
    }

    private function operationQuery(Request $request): Builder
    {
        $query = Operation::query()
            ->with('skills')
            ->withCount(['activeSignups as signed_up_count']);
        $user = $request->user();

        if ($user instanceof User && $user->isApprovedVolunteer()) {
            $query->withExists([
                'activeSignups as is_signed_up' => fn (Builder $signups) => $signups->where('user_id', $user->id),
            ]);
        }

        return $query;
    }

    private function transitionStatus(
        Request $request,
        int $id,
        string $status,
        string $action,
        string $message,
    ): JsonResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($request, $id, $status, $action, $message, $user): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->isArchived()) {
                return response()->json([
                    'message' => 'Archived operations cannot be modified. Unarchive the operation first.',
                ], 409);
            }

            if ($status === Operation::STATUS_CANCELLED && $operation->status === Operation::STATUS_COMPLETED) {
                return response()->json([
                    'message' => 'Completed operations cannot be cancelled.',
                ], 409);
            }

            if ($status === Operation::STATUS_COMPLETED && $operation->status === Operation::STATUS_CANCELLED) {
                return response()->json([
                    'message' => 'Cancelled operations cannot be completed.',
                ], 409);
            }

            $absentMarkedCount = 0;

            if ($status === Operation::STATUS_COMPLETED) {
                $signupsWithoutAttendance = $operation->activeSignups()
                    ->whereDoesntHave('attendance')
                    ->get();

                foreach ($signupsWithoutAttendance as $signup) {
                    $signup->attendance()->create([
                        'status' => Attendance::STATUS_ABSENT,
                        'source' => Attendance::SOURCE_APP,
                        'checkin_at' => null,
                        'checkout_at' => null,
                    ]);
                }

                $absentMarkedCount = $signupsWithoutAttendance->count();
            }

            $volunteerIds = $operation->activeSignups()->pluck('user_id')->unique();

            $operation->status = $status;
            $operation->save();

            User::query()
                ->whereKey($volunteerIds)
                ->get()
                ->each(fn (User $volunteer) => $volunteer->syncOperationAvailability());

            ActivityLog::record(
                $user->id,
                $action,
                'operations',
                ucfirst(str_replace('_', ' ', $action)).' for operation #'.$operation->id.'.',
                $request->ip(),
            );

            $data = [
                'id' => $operation->id,
                'status' => $operation->status,
                'display_status' => $operation->displayStatus(),
            ];

            if ($status === Operation::STATUS_COMPLETED) {
                $data['absent_marked_count'] = $absentMarkedCount;
            }

            return response()->json([
                'data' => $data,
                'message' => $message,
            ], 200);
        });
    }

    /**
     * Sort operations by priority: ongoing (soonest ending), scheduled (soonest starting),
     * completed (most recently finished), then cancelled (most recently cancelled).
     */
    private function applyPriorityOrder(Builder $query, DateTimeInterface $now): void
    {
        $query
            ->orderByRaw(
                'CASE
                    WHEN operations.status = ? AND operations.starts_at <= ? AND operations.ends_at > ? THEN 1
                    WHEN operations.status = ? AND operations.starts_at > ? THEN 2
                    WHEN operations.status = ? THEN 4
                    ELSE 3
                END ASC',
                [
                    Operation::STATUS_SCHEDULED,
                    $now,
                    $now,
                    Operation::STATUS_SCHEDULED,
                    $now,
                    Operation::STATUS_CANCELLED,
                ],
            )
            ->orderByRaw(
                'CASE WHEN operations.status = ? AND operations.starts_at <= ? AND operations.ends_at > ? THEN operations.ends_at END ASC',
                [Operation::STATUS_SCHEDULED, $now, $now],
            )
            ->orderByRaw(
                'CASE WHEN operations.status = ? AND operations.starts_at > ? THEN operations.starts_at END ASC',
                [Operation::STATUS_SCHEDULED, $now],
            )
            ->orderByRaw(
                'CASE WHEN operations.status = ? OR (operations.status != ? AND operations.ends_at <= ?) THEN operations.ends_at END DESC',
                [Operation::STATUS_COMPLETED, Operation::STATUS_CANCELLED, $now],
            )
            ->orderByRaw(
                'CASE WHEN operations.status = ? THEN operations.updated_at END DESC',
                [Operation::STATUS_CANCELLED],
            )
            ->orderBy('operations.id');
    }

    private function setArchivedState(Request $request, int $id, bool $shouldArchive): JsonResponse
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($request, $id, $shouldArchive, $admin): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($shouldArchive) {
                if ($operation->isArchived()) {
                    return response()->json(['message' => 'Operation is already archived.'], 409);
                }

                $displayStatus = $operation->displayStatus();

                if (! in_array($displayStatus, [Operation::STATUS_COMPLETED, Operation::STATUS_CANCELLED], true)) {
                    return response()->json([
                        'message' => 'Only completed or cancelled operations can be archived.',
                    ], 409);
                }

                $operation->archived_at = now();
                $operation->archived_by = $admin->id;
                $action = 'operation_archived';
                $message = 'Operation archived.';
            } else {
                if (! $operation->isArchived()) {
                    return response()->json(['message' => 'Operation is not archived.'], 409);
                }

                $operation->archived_at = null;
                $operation->archived_by = null;
                $action = 'operation_unarchived';
                $message = 'Operation unarchived.';
            }

            $operation->save();

            ActivityLog::record(
                $admin->id,
                $action,
                'operations',
                ucfirst(str_replace('_', ' ', $action)).' for operation #'.$operation->id.'.',
                $request->ip(),
            );

            return response()->json([
                'data' => [
                    'id' => $operation->id,
                    'status' => $operation->status,
                    'display_status' => $operation->displayStatus(),
                    'archived_at' => $operation->archived_at?->toIso8601String(),
                    'archived_by' => $operation->archived_by !== null ? (int) $operation->archived_by : null,
                ],
                'message' => $message,
            ], 200);
        });
    }

    private function filterByDisplayStatus(Builder $query, string $status, DateTimeInterface $now): void
    {
        match ($status) {
            'scheduled' => $query
                ->where('operations.status', Operation::STATUS_SCHEDULED)
                ->where('operations.starts_at', '>', $now),
            'ongoing' => $query
                ->where('operations.status', Operation::STATUS_SCHEDULED)
                ->where('operations.starts_at', '<=', $now)
                ->where('operations.ends_at', '>', $now),
            'completed' => $query->where(function (Builder $operations) use ($now) {
                $operations->where('operations.status', Operation::STATUS_COMPLETED)
                    ->orWhere(function (Builder $scheduled) use ($now) {
                        $scheduled->where('operations.status', '!=', Operation::STATUS_CANCELLED)
                            ->where('operations.ends_at', '<=', $now);
                    });
            }),
            'cancelled' => $query->where('operations.status', Operation::STATUS_CANCELLED),
        };
    }
}
