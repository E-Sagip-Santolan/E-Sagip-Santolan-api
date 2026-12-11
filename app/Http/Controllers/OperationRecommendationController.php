<?php

namespace App\Http\Controllers;

use App\Http\Resources\OperationResource;
use App\Http\Resources\SkillResource;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Services\TopsisVolunteerMatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OperationRecommendationController extends Controller
{
    /**
     * Rank eligible volunteers for a target operation using MCDA / TOPSIS.
     */
    public function recommendedVolunteers(Request $request, int $id, TopsisVolunteerMatcher $matcher): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $operation = Operation::query()->with('skills')->find($id);

        if (! $operation) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $candidates = User::query()
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('status', User::STATUS_APPROVED)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
            ->whereNull('anonymized_at')
            ->whereDoesntHave('signups', function (Builder $signups) use ($operation) {
                $signups->where('operation_id', $operation->id)
                    ->where('status', 'signed_up');
            })
            ->with([
                'volunteerProfile:id,user_id,contact_number,address_area,availability',
                'skills',
            ])
            ->orderBy('id')
            ->get();

        $ranked = $matcher->rankVolunteersForOperation($operation, $candidates);
        $sliced = array_slice($ranked, 0, $limit);

        $slicedUserIds = array_map(
            static fn (array $item): int => (int) $item['user']->id,
            $sliced,
        );
        $signupStatuses = $slicedUserIds === []
            ? []
            : Signup::query()
                ->where('operation_id', $operation->id)
                ->whereIn('user_id', $slicedUserIds)
                ->pluck('status', 'user_id')
                ->all();

        $data = array_map(static function (array $item) use ($request, $signupStatuses): array {
            /** @var User $user */
            $user = $item['user'];

            return [
                'rank' => $item['rank'],
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'contact_number' => $user->volunteerProfile?->contact_number,
                'address_area' => $user->volunteerProfile?->address_area,
                'availability' => $user->volunteerProfile?->availability,
                'skills' => SkillResource::collection($user->skills)->resolve($request),
                'invitation_status' => $signupStatuses[$user->id] ?? null,
                'match_percent' => $item['match_percent'],
                'topsis_score' => $item['topsis_score'],
                'criteria_scores' => $item['criteria_scores'],
                'skill_gap_warning' => $item['skill_gap_warning'],
                'match_percentage' => $item['match_percentage'],
                'match_score' => $item['match_score'],
                'has_schedule_conflict' => $item['has_schedule_conflict'],
                'matched_skill_ids' => $item['matched_skill_ids'],
                'missing_skill_ids' => $item['missing_skill_ids'],
                'distance_km' => $item['distance_km'],
                'recent_hours_30d' => $item['recent_hours_30d'],
                'active_upcoming_signups' => $item['active_upcoming_signups'],
                'distances' => $item['distances'],
            ];
        }, $sliced);

        return response()->json([
            'data' => $data,
            'meta' => [
                'operation_id' => $operation->id,
                'algorithm' => 'TOPSIS',
                'weights' => $matcher->weights(),
                'total_candidates' => count($ranked),
                'returned' => count($data),
            ],
            'message' => 'OK',
        ], 200);
    }

    /**
     * Return open scheduled non-archived operations ranked for the authenticated volunteer by % Match.
     */
    public function recommendedOperations(Request $request, TopsisVolunteerMatcher $matcher): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'hazard_type' => ['sometimes', 'string', Rule::in(Operation::HAZARD_TYPES)],
            'category' => ['sometimes', 'string', Rule::in(Operation::CATEGORIES)],
        ]);

        $limit = (int) ($validated['limit'] ?? 15);
        $now = now();

        $query = Operation::query()
            ->whereNull('operations.archived_at')
            ->where('operations.status', Operation::STATUS_SCHEDULED)
            ->where('operations.starts_at', '>', $now)
            ->whereDoesntHave('signups', function (Builder $signups) use ($user) {
                $signups->where('user_id', $user->id)
                    ->whereIn('status', [Signup::STATUS_SIGNED_UP, Signup::STATUS_DECLINED]);
            })
            ->with('skills')
            ->withCount(['activeSignups as signed_up_count'])
            ->withExists([
                'activeSignups as is_signed_up' => fn (Builder $signups) => $signups->where('user_id', $user->id),
            ]);

        if (isset($validated['hazard_type'])) {
            $query->where('operations.hazard_type', $validated['hazard_type']);
        }

        if (isset($validated['category'])) {
            $query->where('operations.category', $validated['category']);
        }

        $openOperations = $query->get()
            ->filter(static fn (Operation $op): bool => (int) ($op->getAttribute('signed_up_count') ?? 0) < (int) $op->volunteer_slots)
            ->values();

        $result = $matcher->rankOperationsForVolunteer($user, $openOperations);
        $ranked = $result['items'];
        $sliced = array_slice($ranked, 0, $limit);

        $slicedOpIds = array_map(
            static fn (array $item): int => (int) $item['operation']->id,
            $sliced,
        );
        $myStatuses = $slicedOpIds === []
            ? []
            : Signup::query()
                ->where('user_id', $user->id)
                ->whereIn('operation_id', $slicedOpIds)
                ->pluck('status', 'operation_id')
                ->all();

        $data = array_map(static function (array $item) use ($request, $myStatuses): array {
            /** @var Operation $operation */
            $operation = $item['operation'];
            $base = (new OperationResource($operation))->toArray($request);

            return array_merge($base, [
                'rank' => $item['rank'],
                'invitation_status' => $myStatuses[$operation->id] ?? null,
                'match_percent' => $item['match_percent'],
                'topsis_score' => $item['topsis_score'],
                'criteria_scores' => $item['criteria_scores'],
                'skill_gap_warning' => $item['skill_gap_warning'],
                'match_percentage' => $item['match_percentage'],
                'match_score' => $item['match_score'],
                'has_schedule_conflict' => $item['has_schedule_conflict'],
                'matched_skill_ids' => $item['matched_skill_ids'],
                'missing_skill_ids' => $item['missing_skill_ids'],
                'distance_km' => $item['distance_km'],
                'distances' => $item['distances'],
            ]);
        }, $sliced);

        return response()->json([
            'data' => $data,
            'meta' => [
                'algorithm' => 'TOPSIS',
                'weights' => $matcher->weights(),
                'recent_hours_30d' => $result['recent_hours_30d'],
                'total_candidates' => count($ranked),
                'returned' => count($data),
            ],
            'message' => 'OK',
        ], 200);
    }
}
