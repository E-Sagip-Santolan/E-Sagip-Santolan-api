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

        $operationReadiness = (clone $activeOperations)
            ->select(['id', 'title', 'volunteer_slots'])
            ->withCount(['activeSignups as signed_up_count'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->map(fn (Operation $operation): array => [
                'id' => $operation->id,
                'title' => $operation->title,
                'signed_up_count' => (int) $operation->signed_up_count,
                'volunteer_slots' => (int) $operation->volunteer_slots,
            ])
            ->all();

        $approvalQueue = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('status', User::STATUS_PENDING)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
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

        $operationsStatus = (clone $activeOperations)
            ->select(['id', 'title', 'starts_at', 'ends_at', 'status'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(5)
            ->get()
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
            ->all();

        $latestAlert = DB::table('community_items')
            ->where('type', 'emergency_alert')
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->first(['id', 'title', 'body', 'published_at']);

        return response()->json([
            'data' => [
                'active_volunteers' => User::query()
                    ->where('role', User::ROLE_VOLUNTEER)
                    ->where('status', User::STATUS_APPROVED)
                    ->where('is_active', true)
                    ->whereNull('archived_at')
                    ->whereNull('deleted_at')
                    ->count(),
                'active_operations' => (clone $activeOperations)->count(),
                'pending_approvals' => User::query()
                    ->where('role', User::ROLE_VOLUNTEER)
                    ->where('status', User::STATUS_PENDING)
                    ->whereNull('archived_at')
                    ->whereNull('deleted_at')
                    ->count(),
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
