<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrainingModule extends Model
{
    public const HAZARD_FLOOD = 'flood';

    public const HAZARD_FIRE = 'fire';

    public const HAZARD_GENERAL = 'general';

    public const HAZARD_TYPES = [
        self::HAZARD_FLOOD,
        self::HAZARD_FIRE,
        self::HAZARD_GENERAL,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'slug',
        'title',
        'hazard_type',
        'duration_minutes',
        'summary',
        'lesson_points',
        'quiz_questions',
        'passing_score',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'lesson_points' => 'array',
            'quiz_questions' => 'array',
            'passing_score' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function completions(): HasMany
    {
        return $this->hasMany(TrainingCompletion::class);
    }

    /**
     * Strip correct_index and explanation before returning questions to unsubmitted quiz takers.
     *
     * @return array<int, array<string, mixed>>
     */
    public function sanitizedQuestions(): array
    {
        $questions = is_array($this->quiz_questions) ? $this->quiz_questions : [];

        return array_values(array_map(static function (array $q, int $index): array {
            return [
                'index' => $index,
                'question' => (string) ($q['question'] ?? ''),
                'options' => array_values(array_map('strval', (array) ($q['options'] ?? []))),
            ];
        }, $questions, array_keys($questions)));
    }
}
