<?php

namespace App\Services;

use App\Models\Skill;
use App\Support\InputRules;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class OperationPaperScanner
{
    /**
     * Extract an operation draft from an uploaded paperwork photo in memory (never stored).
     *
     * @return array<string, mixed>|null
     */
    public function scan(UploadedFile $image): ?array
    {
        $apiKey = (string) config('services.gemini.key', '');
        $model = trim((string) config('services.gemini.model', 'gemini-3.1-flash-lite'));

        if (trim($apiKey) === '' || $model === '') {
            return null;
        }

        $bytes = $image->getContent();
        if ($bytes === '') {
            return null;
        }

        $mimeType = $image->getMimeType() ?: 'image/jpeg';
        $skills = Skill::query()->orderBy('id')->get(['id', 'name', 'category']);
        $skillList = $skills
            ->map(static fn (Skill $skill): string => "{$skill->id}: {$skill->name} ({$skill->category})")
            ->implode("\n");

        $prompt = <<<PROMPT
Extract Barangay Santolan volunteer operation details from this paperwork photo into a JSON object.
Use only what is written on the form. Do not invent missing values.
Do not copy any personal resident or volunteer PII (names, phone numbers, home addresses).

Return a JSON object with these exact keys:
- "title": string or null (max 255 chars)
- "description": string or null (max 2000 chars)
- "location": string or null (venue/barangay area, max 255 chars)
- "starts_at": ISO-8601 string in Asia/Manila (+08:00) like "2026-12-15T08:00:00+08:00", or null
- "ends_at": ISO-8601 string in Asia/Manila (+08:00) like "2026-12-15T12:00:00+08:00", or null
- "volunteer_slots": integer >= 1 or null
- "skills": array of matching integer skill IDs from the list below (empty array if none match)
- "safety_reminder": string or null (max 2000 chars)
- "warnings": array of short strings noting any missing, unclear, or handwritten fields to verify

Available skills (id: name (category)):
{$skillList}
PROMPT;

        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
            ])
                ->acceptJson()
                ->timeout(15)
                ->post($endpoint, [
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                [
                                    'inline_data' => [
                                        'mime_type' => $mimeType,
                                        'data' => base64_encode($bytes),
                                    ],
                                ],
                                [
                                    'text' => $prompt,
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'maxOutputTokens' => 700,
                        'temperature' => 0.1,
                    ],
                ]);
        } catch (Throwable $e) {
            Log::warning('Gemini paper scan request failed.', [
                'exception' => $e::class,
            ]);

            return null;
        }

        if (! $response->successful()) {
            // Privacy rule: log only the HTTP status code, never image bytes or extracted text.
            Log::warning('Gemini paper scan returned non-success status.', [
                'status' => $response->status(),
            ]);

            return null;
        }

        $rawText = collect($response->json('candidates.0.content.parts', []))
            ->pluck('text')
            ->filter(static fn (mixed $item): bool => is_string($item) && trim($item) !== '')
            ->implode("\n");

        $decoded = $this->decodeJsonPayload($rawText);

        if (! is_array($decoded)) {
            return null;
        }

        $validSkillIds = $skills->pluck('id')->all();

        return $this->sanitizeDraft($decoded, $validSkillIds);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonPayload(string $rawText): ?array
    {
        $trimmed = trim($rawText);

        if ($trimmed === '') {
            return null;
        }

        // Strip optional markdown code fences if the model wraps JSON output.
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches) === 1) {
            $trimmed = trim($matches[1]);
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<int, int>  $validSkillIds
     * @return array<string, mixed>
     */
    private function sanitizeDraft(array $raw, array $validSkillIds): array
    {
        $slots = is_numeric($raw['volunteer_slots'] ?? null)
            ? (int) $raw['volunteer_slots']
            : null;

        if ($slots !== null && ($slots < 1 || $slots > InputRules::MAX_VOLUNTEER_SLOTS)) {
            $slots = max(1, min(InputRules::MAX_VOLUNTEER_SLOTS, $slots));
        }

        $skillIds = collect(is_array($raw['skills'] ?? null) ? $raw['skills'] : [])
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => in_array($id, $validSkillIds, true))
            ->unique()
            ->values()
            ->all();

        $warnings = collect(is_array($raw['warnings'] ?? null) ? $raw['warnings'] : [])
            ->filter(static fn (mixed $item): bool => is_string($item) && trim($item) !== '')
            ->map(static fn (string $item): string => Str::limit(trim($item), 200, ''))
            ->take(10)
            ->values()
            ->all();

        return [
            'title' => $this->sanitizeText($raw['title'] ?? null, 255),
            'description' => $this->sanitizeText($raw['description'] ?? null, 2000),
            'location' => $this->sanitizeText($raw['location'] ?? null, 255),
            'starts_at' => $this->sanitizeDateTime($raw['starts_at'] ?? null),
            'ends_at' => $this->sanitizeDateTime($raw['ends_at'] ?? null),
            'volunteer_slots' => $slots,
            'skills' => $skillIds,
            'safety_reminder' => $this->sanitizeText($raw['safety_reminder'] ?? null, 2000),
            'warnings' => $warnings,
        ];
    }

    private function sanitizeText(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : Str::limit($trimmed, $maxLength, '');
    }

    private function sanitizeDateTime(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value, 'Asia/Manila')
                ->setTimezone('Asia/Manila')
                ->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
