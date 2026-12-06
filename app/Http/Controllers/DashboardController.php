<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        $now = now()->utc();
        $activeOperations = Operation::query()
            ->where('status', Operation::STATUS_SCHEDULED)
            ->where('ends_at', '>', $now);

        // Fetch the top 5 active operations once and reuse them for both dashboard lists.
        $topOperations = (clone $activeOperations)
            ->select(['id', 'title', 'starts_at', 'ends_at', 'volunteer_slots', 'status'])
            ->withCount(['activeSignups as signed_up_count'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(5)
            ->get();

        $operationReadiness = $topOperations
            ->map(fn (Operation $operation): array => [
                'id' => $operation->id,
                'title' => $operation->title,
                'signed_up_count' => (int) $operation->signed_up_count,
                'volunteer_slots' => (int) $operation->volunteer_slots,
            ])
            ->values()
            ->all();

        $operationsStatus = $topOperations
            ->map(fn (Operation $operation): array => [
                'id' => $operation->id,
                'title' => $operation->title,
                'starts_at' => $operation->starts_at
                    ->copy()
                    ->setTimezone('Asia/Manila')
                    ->toIso8601String(),
                'status' => $operation->status,
                'display_status' => $operation->displayStatus(),
            ])
            ->values()
            ->all();

        $approvalQueue = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('status', User::STATUS_PENDING)
            ->whereNull('deleted_at')
            ->whereNull('archived_at')
            ->with(['skills:id,name,category'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(5)
            ->get(['id', 'name', 'created_at'])
            ->map(fn (User $volunteer): array => [
                'id' => $volunteer->id,
                'name' => $volunteer->name,
                'created_at' => $volunteer->created_at
                    ->copy()
                    ->setTimezone('Asia/Manila')
                    ->toIso8601String(),
                'skills' => $volunteer->skills
                    ->map(fn (Skill $skill): array => [
                        'id' => $skill->id,
                        'name' => $skill->name,
                        'category' => $skill->category,
                    ])
                    ->values()
                    ->all(),
            ])
            ->all();

        $latestAlert = DB::table('community_items')
            ->where('type', 'emergency_alert')
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first(['id', 'title', 'body', 'published_at']);

        // Combine approved-active and pending volunteer counts in one portable SQL aggregate.
        $volunteerCounts = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->whereNull('deleted_at')
            ->whereNull('archived_at')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? AND is_active = ? THEN 1 ELSE 0 END), 0) as active_volunteers,
                 COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as pending_approvals',
                [User::STATUS_APPROVED, true, User::STATUS_PENDING],
            )
            ->first();

        $activeOperationsCount = $topOperations->count() < 5
            ? $topOperations->count()
            : (clone $activeOperations)->count();

        return response()->json([
            'data' => [
                'active_volunteers' => (int) ($volunteerCounts?->active_volunteers ?? 0),
                'active_operations' => $activeOperationsCount,
                'pending_approvals' => (int) ($volunteerCounts?->pending_approvals ?? 0),
                'confirmed_attendance' => Attendance::query()
                    ->where('status', Attendance::STATUS_CONFIRMED)
                    ->count(),
                'operation_readiness' => $operationReadiness,
                'approval_queue' => $approvalQueue,
                'operations_status' => $operationsStatus,
                'latest_alert' => $latestAlert === null ? null : [
                    'id' => $latestAlert->id,
                    'title' => $latestAlert->title,
                    'body' => $latestAlert->body,
                    'published_at' => Carbon::parse($latestAlert->published_at)
                        ->setTimezone('Asia/Manila')
                        ->toIso8601String(),
                ],
            ],
            'message' => 'OK',
        ]);
    }
}
