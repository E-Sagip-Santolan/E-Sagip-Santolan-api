<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\TrainingCompletion;
use App\Models\TrainingModule;
use App\Models\User;
use App\Models\VolunteerProfile;
use App\Services\VolunteerReadinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VolunteerReadinessController extends Controller
{
    /**
     * Return the volunteer's current standby state, Go-Bag checklist, training progress, and readiness tier.
     */
    public function show(Request $request, VolunteerReadinessService $readiness): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return response()->json([
            'data' => $readiness->syncAndBuildPayload($user),
            'message' => 'OK',
        ], 200);
    }

    /**
     * Update the volunteer's standby toggle, availability, and/or Go-Bag checked items, then recompute tier.
     */
    public function update(Request $request, VolunteerReadinessService $readiness): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validGoBagKeys = $readiness->validGoBagKeys();

        $validated = $request->validate([
            'standby_enabled' => ['sometimes', 'boolean'],
            'availability' => [
                'sometimes',
                'string',
                Rule::in([
                    VolunteerProfile::AVAILABILITY_AVAILABLE,
                    VolunteerProfile::AVAILABILITY_UNAVAILABLE,
                ]),
            ],
            'go_bag_items' => ['sometimes', 'array', 'max:'.count($validGoBagKeys)],
            'go_bag_items.*' => ['required', 'string', 'distinct', Rule::in($validGoBagKeys)],
        ]);

        $user->loadMissing('volunteerProfile');
        $profile = $user->volunteerProfile;

        if (! $profile) {
            return response()->json(['message' => 'Volunteer profile not found.'], 404);
        }

        if (array_key_exists('availability', $validated)
            && $profile->availability === VolunteerProfile::AVAILABILITY_ON_OPERATION) {
            return response()->json([
                'message' => 'You cannot change availability while currently deployed on an active operation.',
            ], 409);
        }

        $updates = [];

        if (array_key_exists('availability', $validated)) {
            $updates['availability'] = $validated['availability'];
            if ($validated['availability'] === VolunteerProfile::AVAILABILITY_UNAVAILABLE
                && ! array_key_exists('standby_enabled', $validated)) {
                $updates['standby_enabled'] = false;
            }
        }

        if (array_key_exists('standby_enabled', $validated)) {
            $standby = (bool) $validated['standby_enabled'];
            $updates['standby_enabled'] = $standby;

            if ($standby
                && ! array_key_exists('availability', $validated)
                && $profile->availability === VolunteerProfile::AVAILABILITY_UNAVAILABLE) {
                $updates['availability'] = VolunteerProfile::AVAILABILITY_AVAILABLE;
            }

            if ($standby && ($updates['availability'] ?? $profile->availability) === VolunteerProfile::AVAILABILITY_UNAVAILABLE) {
                $updates['standby_enabled'] = false;
            }
        }

        if (array_key_exists('go_bag_items', $validated)) {
            $updates['go_bag_checked_items'] = array_values($validated['go_bag_items']);
            $updates['go_bag_updated_at'] = now();
        }

        if ($updates !== []) {
            $profile->fill($updates)->save();
        }

        $payload = $readiness->syncAndBuildPayload($user->fresh(['volunteerProfile']));

        ActivityLog::record(
            $user->id,
            'readiness_updated',
            'Readiness',
            "tier={$payload['readiness_tier']};standby=".($payload['standby_enabled'] ? '1' : '0'),
            $request->ip(),
        );

        return response()->json([
            'data' => $payload,
            'message' => 'Readiness updated.',
        ], 200);
    }

    /**
     * List active 3-5 minute micro-training modules with the volunteer's completion status.
     */
    public function indexModules(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'hazard_type' => ['sometimes', 'string', Rule::in(TrainingModule::HAZARD_TYPES)],
        ]);

        $query = TrainingModule::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id');

        if (isset($validated['hazard_type'])) {
            $query->where('hazard_type', $validated['hazard_type']);
        }

        $modules = $query->get();

        $completionsByModule = TrainingCompletion::query()
            ->where('user_id', $user->id)
            ->whereIn('training_module_id', $modules->pluck('id'))
            ->get()
            ->keyBy('training_module_id');

        $data = $modules->map(function (TrainingModule $module) use ($completionsByModule): array {
            /** @var TrainingCompletion|null $completion */
            $completion = $completionsByModule->get($module->id);

            return $this->formatModule($module, $completion);
        })->values();

        return response()->json([
            'data' => $data,
            'message' => 'OK',
        ], 200);
    }

    /**
     * Show a single active micro-training module and its sanitized quiz questions.
     */
    public function showModule(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $module = TrainingModule::query()
            ->where('is_active', true)
            ->find($id);

        if (! $module) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $completion = TrainingCompletion::query()
            ->where('user_id', $user->id)
            ->where('training_module_id', $module->id)
            ->first();

        return response()->json([
            'data' => $this->formatModule($module, $completion),
            'message' => 'OK',
        ], 200);
    }

    /**
     * Grade a micro-training quiz attempt, record completion, and recompute readiness tier.
     */
    public function submitQuiz(Request $request, int $id, VolunteerReadinessService $readiness): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $module = TrainingModule::query()
            ->where('is_active', true)
            ->find($id);

        if (! $module) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $questions = is_array($module->quiz_questions) ? array_values($module->quiz_questions) : [];
        $questionCount = count($questions);

        if ($questionCount === 0) {
            return response()->json(['message' => 'This training module has no quiz questions configured.'], 422);
        }

        $validated = $request->validate([
            'answers' => ['required', 'array', 'size:'.$questionCount],
            'answers.*' => ['required', 'integer', 'min:0', 'max:10'],
        ]);

        /** @var array<int, int> $answers */
        $answers = array_values(array_map('intval', $validated['answers']));

        $correctCount = 0;
        $results = [];

        foreach ($questions as $index => $q) {
            $options = array_values((array) ($q['options'] ?? []));
            $selected = $answers[$index];

            if ($selected >= count($options)) {
                return response()->json([
                    'message' => "Answer for question #".($index + 1).' is out of range.',
                    'errors' => [
                        "answers.{$index}" => ['Selected option index is invalid.'],
                    ],
                ], 422);
            }

            $correctIndex = (int) ($q['correct_index'] ?? 0);
            $isCorrect = $selected === $correctIndex;

            if ($isCorrect) {
                $correctCount++;
            }

            $results[] = [
                'index' => $index,
                'selected_index' => $selected,
                'correct_index' => $correctIndex,
                'is_correct' => $isCorrect,
                'explanation' => (string) ($q['explanation'] ?? ''),
            ];
        }

        $scorePercent = (int) round(($correctCount / $questionCount) * 100);
        $passedAttempt = $scorePercent >= (int) $module->passing_score;
        $now = now();

        $existing = TrainingCompletion::query()
            ->where('user_id', $user->id)
            ->where('training_module_id', $module->id)
            ->first();

        $wasAlreadyPassed = (bool) ($existing?->passed ?? false);
        $newlyPassed = $passedAttempt && ! $wasAlreadyPassed;

        if ($existing) {
            $existing->fill([
                'score_percent' => max((int) $existing->score_percent, $scorePercent),
                'passed' => $wasAlreadyPassed || $passedAttempt,
                'attempts' => (int) $existing->attempts + 1,
                'passed_at' => $existing->passed_at ?? ($passedAttempt ? $now : null),
                'last_attempt_at' => $now,
            ])->save();
            $completion = $existing;
        } else {
            $completion = TrainingCompletion::create([
                'user_id' => $user->id,
                'training_module_id' => $module->id,
                'score_percent' => $scorePercent,
                'passed' => $passedAttempt,
                'attempts' => 1,
                'passed_at' => $passedAttempt ? $now : null,
                'last_attempt_at' => $now,
            ]);
        }

        $readinessState = $readiness->syncAndBuildPayload($user->fresh(['volunteerProfile']));

        if ($newlyPassed) {
            ActivityLog::record(
                $user->id,
                'training_quiz_passed',
                'Readiness',
                "module_id={$module->id};score={$scorePercent};tier={$readinessState['readiness_tier']}",
                $request->ip(),
            );
        }

        return response()->json([
            'data' => [
                'module_id' => $module->id,
                'score_percent' => $scorePercent,
                'best_score_percent' => (int) $completion->score_percent,
                'correct_count' => $correctCount,
                'total_questions' => $questionCount,
                'passing_score' => (int) $module->passing_score,
                'passed' => $passedAttempt,
                'module_completed' => (bool) $completion->passed,
                'newly_passed' => $newlyPassed,
                'attempts' => (int) $completion->attempts,
                'results' => $results,
                'readiness_tier' => $readinessState['readiness_tier'],
                'readiness_tier_label' => $readinessState['readiness_tier_label'],
                'training_progress' => $readinessState['training_progress'],
            ],
            'message' => $passedAttempt
                ? 'Quiz passed! Your readiness progress has been updated.'
                : 'Quiz submitted. Review the explanations and try again to reach '.$module->passing_score.'%.',
        ], 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatModule(TrainingModule $module, ?TrainingCompletion $completion): array
    {
        return [
            'id' => $module->id,
            'slug' => $module->slug,
            'title' => $module->title,
            'hazard_type' => $module->hazard_type,
            'duration_minutes' => (int) $module->duration_minutes,
            'summary' => $module->summary,
            'lesson_points' => array_values(array_map('strval', (array) ($module->lesson_points ?? []))),
            'passing_score' => (int) $module->passing_score,
            'questions_count' => count((array) ($module->quiz_questions ?? [])),
            'quiz_questions' => $module->sanitizedQuestions(),
            'progress' => [
                'passed' => (bool) ($completion?->passed ?? false),
                'best_score_percent' => (int) ($completion?->score_percent ?? 0),
                'attempts' => (int) ($completion?->attempts ?? 0),
                'passed_at' => $completion?->passed_at?->setTimezone('Asia/Manila')->toIso8601String(),
            ],
        ];
    }
}
