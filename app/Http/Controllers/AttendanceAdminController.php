<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListAdminAttendanceRequest;
use App\Http\Requests\StoreManualAttendanceRequest;
use App\Http\Resources\AdminAttendanceResource;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceAdminController extends Controller
{
    public function index(ListAdminAttendanceRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = Attendance::query()
            ->with(['signup.user', 'signup.operation']);

        if (isset($filters['operation_id'])) {
            $query->whereHas(
                'signup',
                fn (Builder $signups) => $signups->where('operation_id', $filters['operation_id']),
            );
        }

        if (! empty($filters['mine']) && $request->user()) {
            $userId = $request->user()->id;
            $query->whereHas(
                'signup',
                fn (Builder $signups) => $signups->where('user_id', $userId),
            );
        }

        $counts = [
            'confirmed' => (clone $query)->where('status', Attendance::STATUS_CONFIRMED)->count(),
            'pending' => (clone $query)->where('status', Attendance::STATUS_PENDING)->count(),
            'total' => (clone $query)->count(),
        ];

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $page = (int) ($filters['page'] ?? 1);
        $attendance = $query
            ->orderByDesc('id')
            ->paginate(10, ['*'], 'page', $page);

        return response()->json([
            'data' => AdminAttendanceResource::collection($attendance->items()),
            'counts' => $counts,
            'meta' => [
                'page' => $attendance->currentPage(),
                'per_page' => $attendance->perPage(),
                'total' => $attendance->total(),
                'last_page' => $attendance->lastPage(),
            ],
            'message' => 'OK',
        ], 200);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        return $this->review($request, $id, Attendance::STATUS_CONFIRMED);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        return $this->review($request, $id, Attendance::STATUS_REJECTED);
    }

    public function manual(StoreManualAttendanceRequest $request, int $id): JsonResponse
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();

        return DB::transaction(function () use ($request, $id, $data, $admin): JsonResponse {
            $operation = Operation::query()->lockForUpdate()->find($id);

            if (! $operation) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($operation->status === Operation::STATUS_CANCELLED) {
                return response()->json([
                    'message' => 'Manual attendance cannot be recorded for a cancelled operation.',
                ], 409);
            }

            $signup = $operation->activeSignups()
                ->where('user_id', $data['user_id'])
                ->lockForUpdate()
                ->first();

            if (! $signup) {
                return response()->json([
                    'message' => 'Volunteer is not signed up for this operation.',
                ], 409);
            }

            $attendance = Attendance::query()->updateOrCreate(
                ['signup_id' => $signup->id],
                [
                    'checkin_at' => Carbon::parse($data['checkin_at'])->utc(),
                    'checkout_at' => Carbon::parse($data['checkout_at'])->utc(),
                    'source' => Attendance::SOURCE_MANUAL,
                    'status' => Attendance::STATUS_CONFIRMED,
                    'confirmed_by' => $admin->id,
                    'confirmed_at' => now(),
                ],
            );
            $wasCreated = $attendance->wasRecentlyCreated;
            $attendance->load(['signup.user', 'signup.operation']);
            $attendance->signup->user?->syncOperationAvailability();

            $details = sprintf(
                'attendance_id=%d, volunteer_id=%d, operation_id=%d',
                $attendance->id,
                $attendance->signup->user_id,
                $attendance->signup->operation_id,
            );
            ActivityLog::record($admin->id, 'attendance_manual', 'Attendance', $details, $request->ip());

            return response()->json([
                'data' => new AdminAttendanceResource($attendance),
                'message' => 'Manual attendance recorded.',
            ], $wasCreated ? 201 : 200);
        });
    }

    private function review(Request $request, int $id, string $status): JsonResponse
    {
        $admin = $request->user();

        if (! $admin instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return DB::transaction(function () use ($request, $id, $status, $admin): JsonResponse {
            $attendance = Attendance::query()->lockForUpdate()->find($id);

            if (! $attendance) {
                return response()->json(['message' => 'Not found.'], 404);
            }

            if ($attendance->status !== Attendance::STATUS_PENDING) {
                $action = $status === Attendance::STATUS_CONFIRMED ? 'confirmed' : 'rejected';

                return response()->json([
                    'message' => "Only pending attendance records can be {$action}.",
                ], 409);
            }

            if ($status === Attendance::STATUS_CONFIRMED && $attendance->checkout_at === null) {
                return response()->json([
                    'message' => 'Volunteer has not checked out yet. Use Release & Confirm Early (manual attendance) instead.',
                ], 409);
            }

            $attendance->status = $status;

            if ($status === Attendance::STATUS_CONFIRMED) {
                $attendance->confirmed_by = $admin->id;
                $attendance->confirmed_at = now();
            }

            $attendance->save();
            $attendance->load(['signup.user', 'signup.operation']);

            if ($status === Attendance::STATUS_CONFIRMED) {
                $attendance->signup->user?->syncOperationAvailability();
            }

            $action = $status === Attendance::STATUS_CONFIRMED
                ? 'attendance_confirmed'
                : 'attendance_rejected';
            $details = sprintf(
                'attendance_id=%d, volunteer_id=%d, operation_id=%d',
                $attendance->id,
                $attendance->signup->user_id,
                $attendance->signup->operation_id,
            );

            ActivityLog::record($admin->id, $action, 'Attendance', $details, $request->ip());

            $message = $status === Attendance::STATUS_CONFIRMED
                ? 'Attendance confirmed.'
                : 'Attendance rejected.';

            return response()->json([
                'data' => new AdminAttendanceResource($attendance),
                'message' => $message,
            ], 200);
        });
    }
}
