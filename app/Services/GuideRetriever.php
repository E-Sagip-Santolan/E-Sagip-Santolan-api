<?php

namespace App\Services;

use App\Models\AppHelpEntry;
use App\Models\CommunityItem;
use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use Illuminate\Support\Collection;

class GuideRetriever
{
    /**
     * Common English and Filipino filler words excluded from keyword matching.
     *
     * @var array<int, string>
     */
    private const STOP_WORDS = [
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'your', 'yours', 'with',
        'this', 'that', 'from', 'have', 'has', 'had', 'was', 'were', 'will',
        'would', 'could', 'should', 'can', 'what', 'when', 'where', 'which',
        'who', 'why', 'how', 'does', 'did', 'into', 'about', 'only', 'just',
        'ang', 'mga', 'para', 'may', 'mayroon', 'wala', 'ano', 'saan', 'kailan',
        'paano', 'bakit', 'sino', 'kapag', 'kung', 'ito', 'iyan', 'iyon', 'yung',
        'din', 'rin', 'nang', 'lang', 'lamang', 'naman', 'kasi', 'pero', 'dahil',
    ];

    /**
     * Search approved E-Sagip content for a volunteer's question.
     *
     * @return array{
     *   context: string,
     *   sources: array<int, array{type: string, id: int, title: string}>,
     *   contacts: array<int, array{name: string, phone_number: string}>,
     *   urgent: bool,
     *   has_match: bool,
     *   keyword_answer: string|null
     * }
     */
    public function retrieve(string $question): array
    {
        $normalizedQuestion = mb_strtolower(trim($question));
        $words = $this->extractKeywords($normalizedQuestion);

        $urgent = $this->containsAnyTerm($normalizedQuestion, (array) config('guide.urgent_words', []));
        $wantsDirectory = $this->containsAnyTerm($normalizedQuestion, (array) config('guide.directory_words', []));
        $wantsAdvisory = $this->containsAnyTerm($normalizedQuestion, (array) config('guide.advisory_words', []));

        $topEntries = $this->topMatchedEntries($words);
        $advisories = $this->latestAdvisories();
        $advisoryMatched = $wantsAdvisory || $this->advisoriesMatchWords($advisories, $words);

        $hasMatch = $urgent || $wantsDirectory || $advisoryMatched || $topEntries->isNotEmpty();

        if (! $hasMatch) {
            return [
                'context' => '',
                'sources' => [],
                'contacts' => $this->loadContacts(),
                'urgent' => false,
                'has_match' => false,
                'keyword_answer' => null,
            ];
        }

        $includeDirectory = $urgent || $wantsDirectory;
        $centers = $includeDirectory
            ? EvacuationCenter::query()->orderBy('id')->get()
            : collect();
        $contactsList = $this->loadContacts();

        $sources = [];
        $sections = [];

        foreach ($topEntries as $entry) {
            $sources[] = [
                'type' => $entry['type'],
                'id' => $entry['id'],
                'title' => $entry['title'],
            ];
            $label = $entry['type'] === 'tip' ? 'TIP' : 'APP HELP';
            $sections[] = "[{$label}] {$entry['title']}: {$entry['body']}";
        }

        if ($includeDirectory) {
            foreach ($centers as $center) {
                $sources[] = [
                    'type' => 'center',
                    'id' => (int) $center->id,
                    'title' => $center->name,
                ];
                $note = $center->notes ? " ({$center->notes})" : '';
                $sections[] = "[EVACUATION CENTER] {$center->name} - {$center->address}{$note}";
            }

            if ($contactsList !== []) {
                $contactLines = array_map(
                    static fn (array $contact): string => "{$contact['name']}: {$contact['phone_number']}",
                    $contactsList,
                );
                $sections[] = '[EMERGENCY CONTACTS] '.implode('; ', $contactLines);
            }
        }

        foreach ($advisories as $advisory) {
            $sources[] = [
                'type' => 'advisory',
                'id' => (int) $advisory->id,
                'title' => $advisory->title,
            ];
            $sections[] = "[ADVISORY] {$advisory->title}: {$advisory->body}";
        }

        $maxChars = max(500, (int) config('guide.max_context_chars', 3000));
        $context = mb_substr(implode("\n\n", $sections), 0, $maxChars);

        return [
            'context' => $context,
            'sources' => $sources,
            'contacts' => $urgent ? $contactsList : [],
            'urgent' => $urgent,
            'has_match' => true,
            'keyword_answer' => $this->buildKeywordAnswer($topEntries, $centers, $advisories, $contactsList, $urgent),
        ];
    }

    /**
     * Split lowercased question into unique words of 3 or more characters.
     *
     * @return array<int, string>
     */
    private function extractKeywords(string $normalizedQuestion): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $normalizedQuestion, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $words = array_filter(
            $tokens,
            static fn (string $word): bool => mb_strlen($word) >= 3
                && ! in_array($word, self::STOP_WORDS, true),
        );

        return array_values(array_unique($words));
    }

    /**
     * Score PreparednessTip and AppHelpEntry rows (+3 title/keywords, +1 body) and keep the top 3.
     *
     * @param  array<int, string>  $words
     * @return Collection<int, array{type: string, id: int, title: string, body: string, score: int}>
     */
    private function topMatchedEntries(array $words): Collection
    {
        if ($words === []) {
            return collect();
        }

        $scored = collect();

        foreach (PreparednessTip::query()->orderBy('id')->get() as $tip) {
            $score = $this->scoreText($words, $tip->title, $tip->keywords ?? '', $tip->body);

            if ($score > 0) {
                $scored->push([
                    'type' => 'tip',
                    'id' => (int) $tip->id,
                    'title' => $tip->title,
                    'body' => $tip->body,
                    'score' => $score,
                ]);
            }
        }

        foreach (AppHelpEntry::query()->orderBy('id')->get() as $entry) {
            $score = $this->scoreText($words, $entry->title, $entry->keywords ?? '', $entry->body);

            if ($score > 0) {
                $scored->push([
                    'type' => 'help',
                    'id' => (int) $entry->id,
                    'title' => $entry->title,
                    'body' => $entry->body,
                    'score' => $score,
                ]);
            }
        }

        return $scored
            ->sort(function (array $a, array $b): int {
                if ($a['score'] !== $b['score']) {
                    return $b['score'] <=> $a['score'];
                }

                return $a['id'] <=> $b['id'];
            })
            ->take(3)
            ->values();
    }

    /**
     * @param  array<int, string>  $words
     */
    private function scoreText(array $words, string $title, string $keywords, string $body): int
    {
        $titleAndKeywords = mb_strtolower($title.' '.$keywords);
        $lowerBody = mb_strtolower($body);
        $score = 0;

        foreach ($words as $word) {
            if (str_contains($titleAndKeywords, $word)) {
                $score += 3;
            } elseif (str_contains($lowerBody, $word)) {
                $score += 1;
            }
        }

        return $score;
    }

    /**
     * @return Collection<int, CommunityItem>
     */
    private function latestAdvisories(): Collection
    {
        return CommunityItem::query()
            ->where('status', CommunityItem::STATUS_PUBLISHED)
            ->whereIn('type', [CommunityItem::TYPE_ADVISORY, CommunityItem::TYPE_EMERGENCY_ALERT])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(2)
            ->get(['id', 'type', 'title', 'body']);
    }

    /**
     * @param  Collection<int, CommunityItem>  $advisories
     * @param  array<int, string>  $words
     */
    private function advisoriesMatchWords(Collection $advisories, array $words): bool
    {
        if ($words === [] || $advisories->isEmpty()) {
            return false;
        }

        foreach ($advisories as $advisory) {
            $haystack = mb_strtolower($advisory->title.' '.$advisory->body);

            foreach ($words as $word) {
                if (str_contains($haystack, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $terms
     */
    private function containsAnyTerm(string $normalizedQuestion, array $terms): bool
    {
        foreach ($terms as $term) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower($term), '/').'(?![\p{L}\p{N}])/u';

            if (preg_match($pattern, $normalizedQuestion) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{name: string, phone_number: string}>
     */
    private function loadContacts(): array
    {
        return EmergencyContact::query()
            ->orderBy('id')
            ->get(['name', 'phone_number'])
            ->map(static fn (EmergencyContact $contact): array => [
                'name' => $contact->name,
                'phone_number' => $contact->phone_number,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array{type: string, id: int, title: string, body: string, score: int}>  $topEntries
     * @param  Collection<int, EvacuationCenter>  $centers
     * @param  Collection<int, CommunityItem>  $advisories
     * @param  array<int, array{name: string, phone_number: string}>  $contacts
     */
    private function buildKeywordAnswer(
        Collection $topEntries,
        Collection $centers,
        Collection $advisories,
        array $contacts,
        bool $urgent,
    ): ?string {
        $answer = null;

        if ($topEntries->isNotEmpty()) {
            $top = $topEntries->first();
            $answer = "{$top['title']}: {$top['body']}";
        } elseif ($centers->isNotEmpty()) {
            $lines = $centers->map(
                static fn (EvacuationCenter $center): string => "{$center->name} ({$center->address})"
            )->implode('; ');
            $answer = "Approved evacuation centers: {$lines}.";
        } elseif ($advisories->isNotEmpty()) {
            $first = $advisories->first();
            $answer = "{$first->title}: {$first->body}";
        } elseif ($contacts !== []) {
            $lines = array_map(
                static fn (array $contact): string => "{$contact['name']} ({$contact['phone_number']})",
                $contacts,
            );
            $answer = 'Emergency contacts: '.implode('; ', $lines).'.';
        }

        if ($answer !== null && $urgent) {
            return 'In an emergency, call 911 or the BDRRMC first. '.$answer;
        }

        return $answer;
    }
}
