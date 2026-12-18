<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminPersonalCheckinRequest;
use App\Http\Requests\AdminPersonalCheckoutRequest;
use App\Http\Resources\AdminPersonalAttendanceResource;
use App\Models\AdminAttendance;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminPersonalAttendanceController extends Controller
{
    /**
     * List the authenticated admin's personal duty attendance history.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $baseQuery = AdminAttendance::query()->where('user_id', $user->id);

        $activeShift = (clone $baseQuery)
            ->with('user')
            ->where('status', AdminAttendance::STATUS_ACTIVE)
            ->latest('id')
            ->first();

        $totalShifts = (clone $baseQuery)->count();
        $totalHours = round((float) (clone $baseQuery)
            ->where('status', AdminAttendance::STATUS_COMPLETED)
            ->sum('hours_rendered'), 2);

        $page = max(1, (int) $request->query('page', 1));
        $records = (clone $baseQuery)
            ->with('user')
            ->orderByDesc('id')
            ->paginate(10, ['*'], 'page', $page);

        return response()->json([
            'data' => AdminPersonalAttendanceResource::collection($records->items()),
            'active_shift' => $activeShift ? new AdminPersonalAttendanceResource($activeShift) : null,
            'summary' => [
                'total_shifts' => $totalShifts,
                'total_hours_rendered' => $totalHours,
            ],
            'meta' => [
                'page' => $records->currentPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'last_page' => $records->lastPage(),
            ],
            'message' => 'OK',
        ], 200);
    }

    /**
     * Clock in for the authenticated admin's personal duty shift.
     */
    public function checkin(AdminPersonalCheckinRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();

        return DB::transaction(function () use ($user, $data): JsonResponse {
            $existingActive = AdminAttendance::query()
                ->where('user_id', $user->id)
                ->where('status', AdminAttendance::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if ($existingActive) {
                return response()->json([
                    'message' => 'You are already checked in for an active shift.',
                    'errors' => [
                        'checkin' => ['You are already checked in for an active shift.'],
                    ],
                ], 422);
            }

            $record = AdminAttendance::query()->create([
                'user_id' => $user->id,
                'checked_in_at' => now(),
                'status' => AdminAttendance::STATUS_ACTIVE,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                    ? trim((string) $data['notes'])
                    : null,
            ]);
            $record->load('user');

            return response()->json([
                'data' => new AdminPersonalAttendanceResource($record),
                'message' => 'Checked in successfully.',
            ], 201);
        });
    }

    /**
     * Clock out from the authenticated admin's active duty shift.
     */
    public function checkout(AdminPersonalCheckoutRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validated();

        return DB::transaction(function () use ($user, $data): JsonResponse {
            $activeShift = AdminAttendance::query()
                ->where('user_id', $user->id)
                ->where('status', AdminAttendance::STATUS_ACTIVE)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $activeShift) {
                return response()->json([
                    'message' => 'No active shift found to check out from.',
                    'errors' => [
                        'checkout' => ['No active shift found to check out from.'],
                    ],
                ], 422);
            }

            $now = now();
            $hours = round(max(0, $activeShift->checked_in_at->diffInSeconds($now) / 3600), 2);
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : $activeShift->notes;

            $activeShift->update([
                'checked_out_at' => $now,
                'hours_rendered' => $hours,
                'status' => AdminAttendance::STATUS_COMPLETED,
                'notes' => $notes,
            ]);
            $activeShift->load('user');

            return response()->json([
                'data' => new AdminPersonalAttendanceResource($activeShift),
                'message' => 'Checked out successfully.',
            ], 200);
        });
    }
}
