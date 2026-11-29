<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListAdminAttendanceRequest;
use App\Http\Resources\AdminAttendanceResource;
use App\Models\Attendance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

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
}
