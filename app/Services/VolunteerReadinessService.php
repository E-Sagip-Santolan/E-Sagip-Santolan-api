<?php

namespace App\Services;

use App\Models\TrainingCompletion;
use App\Models\TrainingModule;
use App\Models\User;
use App\Models\VolunteerProfile;

class VolunteerReadinessService
{
    /**
     * Valid Go-Bag item keys defined in config/readiness.php.
     *
     * @return array<int, string>
     */
    public function validGoBagKeys(): array
    {
        /** @var array<int, array{key: string, label: string}> $catalog */
        $catalog = config('readiness.go_bag_items', []);

        return array_values(array_map(
            static fn (array $item): string => (string) $item['key'],
            $catalog,
        ));
    }

    /**
     * Human-readable label for a readiness tier slug.
     */
    public function tierLabel(string $tier): string
    {
        /** @var array<string, string> $tiers */
        $tiers = config('readiness.tiers', []);

        return $tiers[$tier] ?? 'Basic';
    }

    /**
     * Recompute, persist, and format the volunteer's complete readiness state.
     *
     * @return array<string, mixed>
     */
    public function syncAndBuildPayload(User $volunteer): array
    {
        $volunteer->loadMissing('volunteerProfile');
        $profile = $volunteer->volunteerProfile;

        /** @var array<int, array{key: string, label: string}> $catalogConfig */
        $catalogConfig = config('readiness.go_bag_items', []);
        $validKeys = $this->validGoBagKeys();
        $rawChecked = is_array($profile?->go_bag_checked_items) ? $profile->go_bag_checked_items : [];
        $checkedKeys = array_values(array_intersect($validKeys, array_unique(array_map('strval', $rawChecked))));

        $checkedLookup = array_fill_keys($checkedKeys, true);
        $catalog = array_values(array_map(
            static fn (array $item): array => [
                'key' => (string) $item['key'],
                'label' => (string) $item['label'],
                'checked' => isset($checkedLookup[(string) $item['key']]),
            ],
            $catalogConfig,
        ));

        $totalGoBag = count($validKeys);
        $checkedCount = count($checkedKeys);
        $goBagPercent = $totalGoBag > 0 ? (int) round(($checkedCount / $totalGoBag) * 100) : 0;

        $totalModules = TrainingModule::query()->where('is_active', true)->count();
        $passedCount = TrainingCompletion::query()
            ->where('user_id', $volunteer->id)
            ->where('passed', true)
            ->whereHas('module', fn ($q) => $q->where('is_active', true))
            ->count();
        $trainingPercent = $totalModules > 0 ? (int) round(($passedCount / $totalModules) * 100) : 0;

        $standbyEnabled = (bool) ($profile?->standby_enabled ?? false);
        $rapidTargetModules = $totalModules > 0 ? min(3, $totalModules) : 1;

        if ($standbyEnabled && $goBagPercent >= 80 && $passedCount >= $rapidTargetModules) {
            $tier = VolunteerProfile::TIER_RAPID_RESPONDER;
        } elseif ($goBagPercent >= 50 && $passedCount >= 1) {
            $tier = VolunteerProfile::TIER_FIELD_READY;
        } else {
            $tier = VolunteerProfile::TIER_BASIC;
        }

        if ($profile && $profile->readiness_tier !== $tier) {
            $profile->forceFill(['readiness_tier' => $tier])->save();
        }

        [$nextTier, $nextRequirements] = $this->nextTierProgress(
            $tier,
            $standbyEnabled,
            $checkedCount,
            $goBagPercent,
            $passedCount,
            $rapidTargetModules,
        );

        return [
            'standby_enabled' => $standbyEnabled,
            'availability' => $profile?->availability ?? VolunteerProfile::AVAILABILITY_AVAILABLE,
            'readiness_tier' => $tier,
            'readiness_tier_label' => $this->tierLabel($tier),
            'go_bag' => [
                'checked_keys' => $checkedKeys,
                'checked_count' => $checkedCount,
                'total_count' => $totalGoBag,
                'completion_percent' => $goBagPercent,
                'updated_at' => $profile?->go_bag_updated_at?->setTimezone('Asia/Manila')->toIso8601String(),
                'catalog' => $catalog,
            ],
            'training_progress' => [
                'passed_count' => $passedCount,
                'total_modules' => $totalModules,
                'completion_percent' => $trainingPercent,
            ],
            'next_tier' => $nextTier,
            'next_tier_label' => $nextTier ? $this->tierLabel($nextTier) : null,
            'next_tier_requirements' => $nextRequirements,
        ];
    }

    /**
     * @return array{0: string|null, 1: array<int, string>}
     */
    private function nextTierProgress(
        string $currentTier,
        bool $standbyEnabled,
        int $checkedCount,
        int $goBagPercent,
        int $passedCount,
        int $rapidTargetModules,
    ): array {
        if ($currentTier === VolunteerProfile::TIER_RAPID_RESPONDER) {
            return [null, []];
        }

        if ($currentTier === VolunteerProfile::TIER_BASIC) {
            $reqs = [];
            if ($passedCount < 1) {
                $reqs[] = 'Pass at least 1 micro-training safety quiz.';
            }
            if ($goBagPercent < 50) {
                $needed = max(1, 5 - $checkedCount);
                $reqs[] = "Check at least 5 Go-Bag items ({$needed} more needed).";
            }

            return [VolunteerProfile::TIER_FIELD_READY, $reqs];
        }

        $reqs = [];
        if (! $standbyEnabled) {
            $reqs[] = 'Turn on your Standby availability toggle.';
        }
        if ($goBagPercent < 80) {
            $needed = max(1, 8 - $checkedCount);
            $reqs[] = "Check at least 8 Go-Bag items ({$needed} more needed).";
        }
        if ($passedCount < $rapidTargetModules) {
            $needed = $rapidTargetModules - $passedCount;
            $reqs[] = "Pass {$rapidTargetModules} micro-training quizzes ({$needed} more needed).";
        }

        return [VolunteerProfile::TIER_RAPID_RESPONDER, $reqs];
    }
}
