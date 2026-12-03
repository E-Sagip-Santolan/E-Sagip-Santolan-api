<?php

namespace App\Http\Controllers;

use App\Http\Requests\AskGuideRequest;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\GuideRetriever;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class GuideController extends Controller
{
    public function __construct(
        private readonly GuideRetriever $retriever,
        private readonly GeminiClient $geminiClient,
    ) {}

    /**
     * Answer an approved volunteer's question using approved content and Gemini with keyword/fallback safety nets.
     */
    public function ask(AskGuideRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $nowManila = Carbon::now('Asia/Manila');
        $dateKey = $nowManila->toDateString();
        $expiresAt = $nowManila->copy()->endOfDay();

        $userLimit = max(1, (int) config('guide.limits.user_per_day', 30));
        $userKey = "guide:user:{$user->id}:{$dateKey}";

        if ((int) Cache::get($userKey, 0) >= $userLimit) {
            return response()->json([
                'message' => "You have reached today's question limit. Try again tomorrow.",
            ], 429);
        }

        $this->incrementDailyCounter($userKey, $expiresAt);

        $question = (string) $request->validated('question');
        $retrieved = $this->retriever->retrieve($question);

        // No approved content matched (e.g. off-topic): return fixed fallback without calling Gemini.
        if (! $retrieved['has_match']) {
            return response()->json([
                'data' => [
                    'answer' => (string) config('guide.fallback_answer'),
                    'urgent' => $retrieved['urgent'],
                    'source' => 'fallback',
                    'sources' => [],
                    'contacts' => $retrieved['contacts'],
                ],
                'message' => 'OK',
            ], 200);
        }

        $answer = null;
        $source = 'fallback';

        $globalLimit = max(0, (int) config('guide.limits.global_per_day', 300));
        $globalKey = "guide:global:{$dateKey}";
        $hasKey = trim((string) config('services.gemini.key', '')) !== '';

        if ($hasKey && (int) Cache::get($globalKey, 0) < $globalLimit) {
            $this->incrementDailyCounter($globalKey, $expiresAt);
            $geminiAnswer = $this->geminiClient->generate($retrieved['context'], $question);

            if ($geminiAnswer !== null) {
                $answer = $geminiAnswer;
                $source = 'gemini';
            }
        }

        if ($answer === null && $retrieved['keyword_answer'] !== null) {
            $answer = $retrieved['keyword_answer'];
            $source = 'keyword';
        }

        if ($answer === null) {
            $answer = (string) config('guide.fallback_answer');
            $source = 'fallback';
        }

        $contacts = ($retrieved['urgent'] || $source === 'fallback')
            ? $retrieved['contacts']
            : [];

        return response()->json([
            'data' => [
                'answer' => $answer,
                'urgent' => $retrieved['urgent'],
                'source' => $source,
                'sources' => $retrieved['sources'],
                'contacts' => $contacts,
            ],
            'message' => 'OK',
        ], 200);
    }

    private function incrementDailyCounter(string $key, Carbon $expiresAt): int
    {
        Cache::add($key, 0, $expiresAt);

        return (int) Cache::increment($key);
    }
}
