<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReadinessAnalyticsRequest;
use App\Http\Resources\ReadinessAnalyticsResource;
use App\Http\Resources\VolunteerReadinessSummaryResource;
use App\Models\User;
use App\Services\ReadinessAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

        $data = $this->analytics->buildAdminAnalytics($months, $hazardType);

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
