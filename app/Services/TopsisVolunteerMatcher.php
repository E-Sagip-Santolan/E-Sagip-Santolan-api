<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TopsisVolunteerMatcher
{
    public const WEIGHT_SKILL_MATCH = 0.40;

    public const WEIGHT_ZONE_PROXIMITY = 0.25;

    public const WEIGHT_RELIABILITY = 0.20;

    public const WEIGHT_WORKLOAD_FATIGUE = 0.15;

    public const FATIGUE_WINDOW_DAYS = 30;

    public const FATIGUE_HOURS_SCALE = 40.0;

    /**
     * Return criterion weights used in the TOPSIS decision matrix (100% total).
     *
     * @return array<string, float>
     */
    public function weights(): array
    {
        return [
            'skill_match' => self::WEIGHT_SKILL_MATCH,
            'zone_proximity' => self::WEIGHT_ZONE_PROXIMITY,
            'reliability' => self::WEIGHT_RELIABILITY,
            'workload_fatigue' => self::WEIGHT_WORKLOAD_FATIGUE,
        ];
    }

    /**
     * Rank candidate volunteers for a target operation using TOPSIS.
     *
     * @param  Collection<int, User>  $volunteers
     * @return array<int, array<string, mixed>>
     */
    public function rankVolunteersForOperation(Operation $operation, Collection $volunteers): array
    {
        if ($volunteers->isEmpty()) {
            return [];
        }

        $operation->loadMissing('skills');
        $requiredSkillsById = $operation->skills
            ->keyBy(static fn (Skill $skill): int => (int) $skill->id);
        $requiredSkillIds = array_keys($requiredSkillsById->all());

        $operationZone = $this->resolveZone($operation->zone_code);
        $userIds = $volunteers->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $recentHoursByUser = $this->recentConfirmedHoursByUsers($userIds);
        $reliabilityByUser = $this->reliabilityByUsers($userIds);
        $upcomingSignupsByUser = $this->activeUpcomingSignupsCountByUsers($userIds);
        $conflictingUserIds = $this->sameDayConflictingUserIds($operation, $userIds);

        $entries = [];

        foreach ($volunteers as $volunteer) {
            $uid = (int) $volunteer->id;
            $volunteerSkillIds = $volunteer->skills
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            [$skillScore, $matchedSkillIds, $missingSkillIds, $skillGapWarning] = $this->evaluateSkillMatch(
                $requiredSkillIds,
                $requiredSkillsById,
                $volunteerSkillIds,
            );

            $addressArea = $volunteer->volunteerProfile?->address_area;
            [$proximityScore, $distanceKm] = $this->evaluateZoneProximity(
                $operationZone,
                $addressArea,
            );

            $reliabilityScore = $reliabilityByUser[$uid] ?? 0.5;
            $hasConflict = isset($conflictingUserIds[$uid]);
            $availability = $volunteer->volunteerProfile?->availability ?? VolunteerProfile::AVAILABILITY_AVAILABLE;
            $recentHours = $recentHoursByUser[$uid] ?? 0.0;
            $upcomingCount = $upcomingSignupsByUser[$uid] ?? 0;

            $workloadFatigueScore = $this->evaluateWorkloadFatigueScore(
                $availability,
                $hasConflict,
                $upcomingCount,
                $recentHours,
            );

            $entries[] = [
                'user' => $volunteer,
                'matched_skill_ids' => $matchedSkillIds,
                'missing_skill_ids' => $missingSkillIds,
                'skill_gap_warning' => $skillGapWarning,
                'distance_km' => $distanceKm,
                'has_schedule_conflict' => $hasConflict,
                'recent_hours_30d' => $recentHours,
                'active_upcoming_signups' => $upcomingCount,
                'criteria_scores' => [
                    'skill_match' => $skillScore,
                    'zone_proximity' => $proximityScore,
                    'reliability' => $reliabilityScore,
                    'workload_fatigue' => $workloadFatigueScore,
                ],
                // Cost value in [0, 1]: 0.0 = fresh & available, 1.0 = unavailable or fully fatigued.
                'fatigue_cost' => round(1.0 - $workloadFatigueScore, 4),
            ];
        }

        $scored = $this->applyTopsis($entries);

        usort($scored, static function (array $a, array $b): int {
            return $b['topsis_score'] <=> $a['topsis_score']
                ?: $b['criteria_scores']['skill_match'] <=> $a['criteria_scores']['skill_match']
                ?: $b['criteria_scores']['zone_proximity'] <=> $a['criteria_scores']['zone_proximity']
                ?: $b['criteria_scores']['reliability'] <=> $a['criteria_scores']['reliability']
                ?: $a['recent_hours_30d'] <=> $b['recent_hours_30d']
                ?: $a['user']->id <=> $b['user']->id;
        });

        foreach ($scored as $index => &$item) {
            $item['rank'] = $index + 1;
        }
        unset($item);

        return $scored;
    }

    /**
     * Rank candidate open upcoming operations for an authenticated volunteer using TOPSIS.
     *
     * @param  Collection<int, Operation>  $operations
     * @return array{items: array<int, array<string, mixed>>, recent_hours_30d: float}
     */
    public function rankOperationsForVolunteer(User $volunteer, Collection $operations): array
    {
        $volunteer->loadMissing(['volunteerProfile', 'skills']);
        $uid = (int) $volunteer->id;
        $recentHours = $this->recentConfirmedHoursByUsers([$uid])[$uid] ?? 0.0;

        if ($operations->isEmpty()) {
            return [
                'items' => [],
                'recent_hours_30d' => $recentHours,
            ];
        }

        $volunteerSkillIds = $volunteer->skills
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $addressArea = $volunteer->volunteerProfile?->address_area;
        $availability = $volunteer->volunteerProfile?->availability ?? VolunteerProfile::AVAILABILITY_AVAILABLE;
        $reliabilityScore = $this->reliabilityByUsers([$uid])[$uid] ?? 0.5;
        $upcomingCount = $this->activeUpcomingSignupsCountByUsers([$uid])[$uid] ?? 0;
        $busyManilaDays = $this->activeSignupManilaDays($volunteer);

        $entries = [];

        foreach ($operations as $operation) {
            $operation->loadMissing('skills');
            $requiredSkillsById = $operation->skills
                ->keyBy(static fn (Skill $skill): int => (int) $skill->id);
            $requiredSkillIds = array_keys($requiredSkillsById->all());

            [$skillScore, $matchedSkillIds, $missingSkillIds, $skillGapWarning] = $this->evaluateSkillMatch(
                $requiredSkillIds,
                $requiredSkillsById,
                $volunteerSkillIds,
            );

            $operationZone = $this->resolveZone($operation->zone_code);
            [$proximityScore, $distanceKm] = $this->evaluateZoneProximity(
                $operationZone,
                $addressArea,
            );

            $manilaDay = $operation->starts_at?->copy()->setTimezone('Asia/Manila')->format('Y-m-d');
            $hasConflict = $manilaDay !== null && isset($busyManilaDays[$manilaDay]);

            $workloadFatigueScore = $this->evaluateWorkloadFatigueScore(
                $availability,
                $hasConflict,
                $upcomingCount,
                $recentHours,
            );

            $entries[] = [
                'operation' => $operation,
                'matched_skill_ids' => $matchedSkillIds,
                'missing_skill_ids' => $missingSkillIds,
                'skill_gap_warning' => $skillGapWarning,
                'distance_km' => $distanceKm,
                'has_schedule_conflict' => $hasConflict,
                'recent_hours_30d' => $recentHours,
                'active_upcoming_signups' => $upcomingCount,
                'criteria_scores' => [
                    'skill_match' => $skillScore,
                    'zone_proximity' => $proximityScore,
                    'reliability' => $reliabilityScore,
                    'workload_fatigue' => $workloadFatigueScore,
                ],
                'fatigue_cost' => round(1.0 - $workloadFatigueScore, 4),
            ];
        }

        $scored = $this->applyTopsis($entries);

        usort($scored, static function (array $a, array $b): int {
            return $b['topsis_score'] <=> $a['topsis_score']
                ?: $b['criteria_scores']['skill_match'] <=> $a['criteria_scores']['skill_match']
                ?: $b['criteria_scores']['zone_proximity'] <=> $a['criteria_scores']['zone_proximity']
                ?: ($a['operation']->starts_at?->getTimestamp() ?? 0) <=> ($b['operation']->starts_at?->getTimestamp() ?? 0)
                ?: $a['operation']->id <=> $b['operation']->id;
        });

        foreach ($scored as $index => &$item) {
            $item['rank'] = $index + 1;
        }
        unset($item);

        return [
            'items' => $scored,
            'recent_hours_30d' => $recentHours,
        ];
    }

    /**
     * Execute vector-normalized TOPSIS across the 3 benefit criteria and 1 cost criterion
     * (`workload_fatigue` evaluated as raw fatigue cost in [0, 1]), anchored by domain bounds
     * so single-candidate and uniform-column cases remain well-defined.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function applyTopsis(array $entries): array
    {
        $positiveAnchor = [
            'skill_match' => 1.0,
            'zone_proximity' => 1.0,
            'reliability' => 1.0,
            'workload_fatigue' => 0.0, // Cost criterion: 0.0 fatigue cost is ideal best.
        ];

        $negativeAnchor = [
            'skill_match' => 0.0,
            'zone_proximity' => 0.0,
            'reliability' => 0.0,
            'workload_fatigue' => 1.0, // Cost criterion: 1.0 fatigue cost is ideal worst.
        ];

        $matrix = array_map(static fn (array $entry): array => [
            'skill_match' => (float) $entry['criteria_scores']['skill_match'],
            'zone_proximity' => (float) $entry['criteria_scores']['zone_proximity'],
            'reliability' => (float) $entry['criteria_scores']['reliability'],
            'workload_fatigue' => (float) $entry['fatigue_cost'],
        ], $entries);
        $matrix[] = $positiveAnchor;
        $matrix[] = $negativeAnchor;

        $weights = $this->weights();
        $norms = [];

        foreach (array_keys($weights) as $key) {
            $sumSquares = 0.0;
            foreach ($matrix as $row) {
                $val = (float) $row[$key];
                $sumSquares += $val * $val;
            }
            $norms[$key] = $sumSquares > 0.0 ? sqrt($sumSquares) : 1.0;
        }

        $weighted = [];
        foreach ($matrix as $rowIndex => $row) {
            foreach ($weights as $key => $weight) {
                $weighted[$rowIndex][$key] = ($row[$key] / $norms[$key]) * $weight;
            }
        }

        $benefitKeys = ['skill_match', 'zone_proximity', 'reliability'];
        $idealBest = [];
        $idealWorst = [];

        foreach (array_keys($weights) as $key) {
            $column = array_column($weighted, $key);
            if (in_array($key, $benefitKeys, true)) {
                $idealBest[$key] = max($column);
                $idealWorst[$key] = min($column);
            } else {
                $idealBest[$key] = min($column);
                $idealWorst[$key] = max($column);
            }
        }

        foreach ($entries as $index => &$entry) {
            $distBestSq = 0.0;
            $distWorstSq = 0.0;

            foreach (array_keys($weights) as $key) {
                $val = $weighted[$index][$key];
                $distBestSq += ($val - $idealBest[$key]) ** 2;
                $distWorstSq += ($val - $idealWorst[$key]) ** 2;
            }

            $distBest = sqrt($distBestSq);
            $distWorst = sqrt($distWorstSq);
            $denom = $distBest + $distWorst;
            $closeness = $denom > 0.0 ? ($distWorst / $denom) : 0.0;

            $score = round($closeness, 4);
            $percentInt = (int) round($closeness * 100);

            $entry['topsis_score'] = $score;
            $entry['match_percent'] = $percentInt;
            $entry['match_score'] = $score;
            $entry['match_percentage'] = round($closeness * 100, 1);
            $entry['distances'] = [
                'ideal_best' => round($distBest, 4),
                'ideal_worst' => round($distWorst, 4),
            ];
            unset($entry['fatigue_cost']);
        }
        unset($entry);

        return $entries;
    }

    /**
     * @param  array<int, int>  $requiredSkillIds
     * @param  Collection<int, Skill>  $requiredSkillsById
     * @param  array<int, int>  $volunteerSkillIds
     * @return array{0: float, 1: array<int, int>, 2: array<int, int>, 3: string|null}
     */
    private function evaluateSkillMatch(
        array $requiredSkillIds,
        Collection $requiredSkillsById,
        array $volunteerSkillIds,
    ): array {
        if ($requiredSkillIds === []) {
            return [1.0, [], [], null];
        }

        $matched = array_values(array_intersect($requiredSkillIds, $volunteerSkillIds));
        $missing = array_values(array_diff($requiredSkillIds, $volunteerSkillIds));
        $score = round(count($matched) / count($requiredSkillIds), 4);

        $warning = null;
        if ($missing !== []) {
            $missingNames = array_values(array_filter(array_map(
                static fn (int $id): string => (string) ($requiredSkillsById->get($id)?->name ?? ''),
                $missing,
            )));
            $warning = 'Missing required skills: '.implode(', ', $missingNames);
        }

        return [$score, $matched, $missing, $warning];
    }

    /**
     * Haversine proximity between operation zone_code and volunteer address_area against
     * config/zones.php static coordinates; returns 0.5 neutral when either is unset/unmatched.
     *
     * @param  array<string, mixed>|null  $operationZone
     * @return array{0: float, 1: float|null}
     */
    private function evaluateZoneProximity(?array $operationZone, ?string $volunteerArea): array
    {
        $volunteerZone = $this->resolveZone($volunteerArea);

        if ($operationZone === null || $volunteerZone === null) {
            return [0.5, null];
        }

        if ($operationZone['code'] === $volunteerZone['code']) {
            return [1.0, 0.0];
        }

        $distanceKm = $this->haversineKm(
            (float) $operationZone['latitude'],
            (float) $operationZone['longitude'],
            (float) $volunteerZone['latitude'],
            (float) $volunteerZone['longitude'],
        );

        return [round(1.0 / (1.0 + (2.0 * $distanceKm)), 4), round($distanceKm, 3)];
    }

    /**
     * Workload / Fatigue criterion score in [0, 1]:
     * 1.0 when available with 0 active upcoming sign-ups and 0 recent confirmed hours,
     * penalized by recent confirmed hours and active upcoming sign-ups, and 0.0 if unavailable
     * or conflicted on the same Manila calendar day.
     */
    private function evaluateWorkloadFatigueScore(
        string $availability,
        bool $hasConflict,
        int $activeUpcomingSignups,
        float $recentConfirmedHours,
    ): float {
        if ($availability === VolunteerProfile::AVAILABILITY_UNAVAILABLE || $hasConflict) {
            return 0.0;
        }

        $base = $availability === VolunteerProfile::AVAILABILITY_ON_OPERATION ? 0.6 : 1.0;
        $signupPenalty = min(0.6, 0.20 * max(0, $activeUpcomingSignups));
        $hoursPenalty = min(0.6, max(0.0, $recentConfirmedHours) / self::FATIGUE_HOURS_SCALE);

        return round(max(0.0, min(1.0, $base - $signupPenalty - $hoursPenalty)), 4);
    }

    /**
     * Resolve a zone code or free-text Santolan sitio/address to a configured zone entry.
     *
     * @return array<string, mixed>|null
     */
    public function resolveZone(?string $value): ?array
    {
        $needle = mb_strtolower(trim((string) $value));

        if ($needle === '') {
            return null;
        }

        /** @var array<int, array<string, mixed>> $zones */
        $zones = config('zones.santolan', []);

        foreach ($zones as $zone) {
            $code = mb_strtolower((string) ($zone['code'] ?? ''));
            $name = mb_strtolower((string) ($zone['name'] ?? ''));

            if ($needle === $code || $needle === $name) {
                return $zone;
            }
        }

        foreach ($zones as $zone) {
            $codePhrase = str_replace('_', ' ', mb_strtolower((string) ($zone['code'] ?? '')));
            $name = mb_strtolower((string) ($zone['name'] ?? ''));
            $primaryName = trim(explode('/', explode('(', $name)[0])[0]);

            if (($codePhrase !== '' && str_contains($needle, $codePhrase))
                || ($primaryName !== '' && (str_contains($needle, $primaryName) || str_contains($primaryName, $needle)))) {
                return $zone;
            }
        }

        return null;
    }

    private function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLon / 2) ** 2);

        return 2 * $earthRadiusKm * asin(min(1.0, sqrt($a)));
    }

    /**
     * Confirmed attendance ratio per user, using 0.5 neutral baseline for new volunteers
     * with 0 evaluated historical sign-ups.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, float>
     */
    private function reliabilityByUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $now = now()->utc();

        $signups = Signup::query()
            ->with(['operation:id,status,ends_at', 'attendance:id,signup_id,status'])
            ->whereIn('user_id', $userIds)
            ->where('status', Signup::STATUS_SIGNED_UP)
            ->get();

        $evaluated = [];
        $confirmed = [];

        foreach ($signups as $signup) {
            $uid = (int) $signup->user_id;
            $attStatus = $signup->attendance?->status;
            $op = $signup->operation;

            $isEvaluated = in_array($attStatus, [
                Attendance::STATUS_CONFIRMED,
                Attendance::STATUS_REJECTED,
                Attendance::STATUS_ABSENT,
            ], true)
                || ($op !== null && ($op->status === Operation::STATUS_COMPLETED || ($op->ends_at && $op->ends_at->lte($now))));

            if (! $isEvaluated) {
                continue;
            }

            $evaluated[$uid] = ($evaluated[$uid] ?? 0) + 1;
            if ($attStatus === Attendance::STATUS_CONFIRMED) {
                $confirmed[$uid] = ($confirmed[$uid] ?? 0) + 1;
            }
        }

        $ratios = [];
        foreach ($userIds as $uid) {
            $total = $evaluated[$uid] ?? 0;
            $ratios[$uid] = $total === 0
                ? 0.5
                : round(($confirmed[$uid] ?? 0) / $total, 4);
        }

        return $ratios;
    }

    /**
     * Count active upcoming scheduled sign-ups per user (excluding early-released check-outs).
     *
     * @param  array<int, int>  $userIds
     * @return array<int, int>
     */
    private function activeUpcomingSignupsCountByUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $now = now()->utc();

        $rows = Signup::query()
            ->whereIn('user_id', $userIds)
            ->where('status', Signup::STATUS_SIGNED_UP)
            ->whereHas('operation', function (Builder $operations) use ($now) {
                $operations->where('operations.status', Operation::STATUS_SCHEDULED)
                    ->where('operations.ends_at', '>', $now);
            })
            ->whereDoesntHave('attendance', function (Builder $attendance) {
                $attendance->where('status', Attendance::STATUS_CONFIRMED)
                    ->whereNotNull('checkout_at');
            })
            ->selectRaw('user_id, COUNT(*) as aggregate_count')
            ->groupBy('user_id')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->user_id] = (int) $row->aggregate_count;
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, float>
     */
    private function recentConfirmedHoursByUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $windowStart = now()->subDays(self::FATIGUE_WINDOW_DAYS);

        $records = Attendance::query()
            ->with('signup:id,user_id')
            ->where('status', Attendance::STATUS_CONFIRMED)
            ->whereNotNull('checkin_at')
            ->whereNotNull('checkout_at')
            ->where('checkin_at', '>=', $windowStart)
            ->whereHas('signup', fn (Builder $signups) => $signups->whereIn('user_id', $userIds))
            ->get();

        $totals = [];

        foreach ($records as $record) {
            $uid = (int) $record->signup->user_id;
            $totals[$uid] = round(($totals[$uid] ?? 0.0) + $record->hours(), 2);
        }

        return $totals;
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, true>
     */
    private function sameDayConflictingUserIds(Operation $operation, array $userIds): array
    {
        if ($userIds === [] || ! $operation->starts_at) {
            return [];
        }

        $now = now()->utc();
        $manilaStart = $operation->starts_at->copy()->setTimezone('Asia/Manila');
        $dayStart = $manilaStart->copy()->startOfDay()->setTimezone(config('app.timezone'));
        $dayEnd = $manilaStart->copy()->addDay()->startOfDay()->setTimezone(config('app.timezone'));

        $conflictingIds = Signup::query()
            ->whereIn('user_id', $userIds)
            ->where('status', Signup::STATUS_SIGNED_UP)
            ->where('operation_id', '!=', $operation->id)
            ->whereHas('operation', function (Builder $operations) use ($dayStart, $dayEnd, $now) {
                $operations->where('operations.status', Operation::STATUS_SCHEDULED)
                    ->where('operations.ends_at', '>', $now)
                    ->where('operations.starts_at', '>=', $dayStart->toDateTimeString())
                    ->where('operations.starts_at', '<', $dayEnd->toDateTimeString());
            })
            ->whereDoesntHave('attendance', function (Builder $attendance) {
                $attendance->where('status', Attendance::STATUS_CONFIRMED)
                    ->whereNotNull('checkout_at');
            })
            ->pluck('user_id')
            ->all();

        $lookup = [];
        foreach ($conflictingIds as $uid) {
            $lookup[(int) $uid] = true;
        }

        return $lookup;
    }

    /**
     * @return array<string, true>
     */
    private function activeSignupManilaDays(User $volunteer): array
    {
        $now = now()->utc();

        $signups = $volunteer->signups()
            ->with('operation:id,starts_at,ends_at,status')
            ->where('status', Signup::STATUS_SIGNED_UP)
            ->whereHas('operation', function (Builder $operations) use ($now) {
                $operations->where('operations.status', Operation::STATUS_SCHEDULED)
                    ->where('operations.ends_at', '>', $now);
            })
            ->whereDoesntHave('attendance', function (Builder $attendance) {
                $attendance->where('status', Attendance::STATUS_CONFIRMED)
                    ->whereNotNull('checkout_at');
            })
            ->get();

        $days = [];
        foreach ($signups as $signup) {
            $day = $signup->operation?->starts_at?->copy()->setTimezone('Asia/Manila')->format('Y-m-d');
            if ($day !== null) {
                $days[$day] = true;
            }
        }

        return $days;
    }
}
