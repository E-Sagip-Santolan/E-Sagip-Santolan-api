<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReadinessAnalyticsRequest;
use App\Http\Resources\ReadinessAnalyticsResource;
use App\Http\Resources\VolunteerReadinessSummaryResource;
use App\Models\User;
use App\Services\ReadinessAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly ReadinessAnalyticsService $analytics,
    ) {}

    public function adminReadiness(ReadinessAnalyticsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $months = (int) ($filters['months'] ?? 12);
        $hazardType = $filters['hazard_type'] ?? null;

        $cacheKey = 'admin_readiness_'.$months.'_'.($hazardType ?? 'all');
        $data = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($months, $hazardType): array {
            return $this->analytics->buildAdminAnalytics($months, $hazardType);
        });

        return response()->json([
            'data' => new ReadinessAnalyticsResource($data),
            'message' => 'OK',
        ]);
    }

    public function volunteerSummary(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $this->analytics->buildVolunteerSummary($user);

        return response()->json([
            'data' => new VolunteerReadinessSummaryResource($data),
            'message' => 'OK',
        ]);
    }
}
