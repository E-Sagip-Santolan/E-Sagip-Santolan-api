<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Illuminate\Database\Eloquent\Builder;

class ReadinessAnalyticsService
{
    public function __construct(
        private readonly OpenMeteoClient $openMeteo,
        private readonly VolunteerReadinessService $readinessService,
    ) {}

    /**
     * Build seasonal pattern, readiness, skill-gap, and zone activity analytics for admins.
     *
     * @return array<string, mixed>
     */
    public function buildAdminAnalytics(int $months = 12, ?string $hazardType = null): array
    {
        return [
            'volunteer_readiness' => $this->buildVolunteerReadiness(),
            'monthly_trends' => $this->buildMonthlyTrends($months, $hazardType),
            'skill_gaps' => $this->buildSkillGaps($hazardType),
            'zone_activity' => $this->buildZoneActivity($hazardType),
            'seasonal_weather' => $this->openMeteo->getSantolanSummary(),
            'planning_note' => 'Weather data is provided strictly for Barangay Santolan volunteer readiness planning, not official PAGASA storm forecasting.',
        ];
    }

    /**
     * Build a lightweight readiness & weather summary for an approved volunteer.
     *
     * @return array<string, mixed>
     */
    public function buildVolunteerSummary(User $volunteer): array
    {
        $volunteer->loadMissing('volunteerProfile');

        $confirmedAttendances = Attendance::query()
            ->where('status', Attendance::STATUS_CONFIRMED)
            ->whereHas('signup', fn (Builder $q) => $q->where('user_id', $volunteer->id))
            ->get();

        $confirmedHours = round(
            $confirmedAttendances->sum(static fn (Attendance $a): float => (float) ($a->hours() ?? 0)),
            2,
        );

        $upcomingSignupsCount = $volunteer->signups()
            ->where('status', Signup::STATUS_SIGNED_UP)
            ->whereHas('operation', function (Builder $q): void {
                $q->whereNull('archived_at')
                    ->where('status', Operation::STATUS_SCHEDULED)
                    ->where('ends_at', '>', now());
            })
            ->count();

        $readinessState = $this->readinessService->syncAndBuildPayload($volunteer);

        return [
            'availability' => $volunteer->volunteerProfile?->availability ?? VolunteerProfile::AVAILABILITY_AVAILABLE,
            'standby_enabled' => $readinessState['standby_enabled'],
            'readiness_tier' => $readinessState['readiness_tier'],
            'readiness_tier_label' => $readinessState['readiness_tier_label'],
            'go_bag_completion_percent' => $readinessState['go_bag']['completion_percent'],
            'passed_trainings_count' => $readinessState['training_progress']['passed_count'],
            'skills_count' => $volunteer->skills()->count(),
            'completed_operations_count' => $confirmedAttendances->count(),
            'confirmed_hours' => $confirmedHours,
            'upcoming_signups_count' => $upcomingSignupsCount,
            'seasonal_weather' => $this->openMeteo->getSantolanSummary(),
            'planning_note' => 'Weather data is provided strictly for Barangay Santolan volunteer readiness planning, not official PAGASA storm forecasting.',
        ];
    }

    /**
     * @return array<string, int|float>
     */
    private function buildVolunteerReadiness(): array
    {
        $baseQuery = VolunteerProfile::query()
            ->whereHas('user', function (Builder $q): void {
                $q->where('role', User::ROLE_VOLUNTEER)
                    ->where('status', User::STATUS_APPROVED)
                    ->where('is_active', true)
                    ->whereNull('archived_at')
                    ->whereNull('deleted_at');
            });

        $counts = (clone $baseQuery)
            ->selectRaw('availability, COUNT(*) as total')
            ->groupBy('availability')
            ->pluck('total', 'availability');

        $standbyCount = (clone $baseQuery)->where('standby_enabled', true)->count();
        $tierCounts = (clone $baseQuery)
            ->selectRaw('readiness_tier, COUNT(*) as total')
            ->groupBy('readiness_tier')
            ->pluck('total', 'readiness_tier');

        $available = (int) ($counts[VolunteerProfile::AVAILABILITY_AVAILABLE] ?? 0);
        $onOperation = (int) ($counts[VolunteerProfile::AVAILABILITY_ON_OPERATION] ?? 0);
        $unavailable = (int) ($counts[VolunteerProfile::AVAILABILITY_UNAVAILABLE] ?? 0);
        $total = $available + $onOperation + $unavailable;

        return [
            'available' => $available,
            'on_operation' => $onOperation,
            'unavailable' => $unavailable,
            'standby_enabled' => $standbyCount,
            'tiers' => [
                'basic' => (int) ($tierCounts[VolunteerProfile::TIER_BASIC] ?? 0),
                'field_ready' => (int) ($tierCounts[VolunteerProfile::TIER_FIELD_READY] ?? 0),
                'rapid_responder' => (int) ($tierCounts[VolunteerProfile::TIER_RAPID_RESPONDER] ?? 0),
            ],
            'total_approved' => $total,
            'readiness_rate_percent' => $total > 0 ? round(($available / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildMonthlyTrends(int $months, ?string $hazardType): array
    {
        $manilaNow = now()->setTimezone('Asia/Manila');
        $windowStart = $manilaNow->copy()->startOfMonth()->subMonths($months - 1)->utc();

        $buckets = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $monthKey = $manilaNow->copy()->startOfMonth()->subMonths($i)->format('Y-m');
            $buckets[$monthKey] = [
                'month' => $monthKey,
                'operations_count' => 0,
                'flood_count' => 0,
                'fire_count' => 0,
                'confirmed_attendances' => 0,
                'total_confirmed_hours' => 0.0,
            ];
        }

        $operations = Operation::query()
            ->whereNull('archived_at')
            ->where('starts_at', '>=', $windowStart)
            ->when($hazardType !== null, fn (Builder $q) => $q->where('hazard_type', $hazardType))
            ->with([
                'signups.attendance' => fn ($q) => $q->where('status', Attendance::STATUS_CONFIRMED),
            ])
            ->get();

        foreach ($operations as $operation) {
            if (! $operation->starts_at) {
                continue;
            }

            $key = $operation->starts_at->copy()->setTimezone('Asia/Manila')->format('Y-m');
            if (! isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['operations_count']++;
            if ($operation->hazard_type === Operation::HAZARD_FLOOD) {
                $buckets[$key]['flood_count']++;
            } elseif ($operation->hazard_type === Operation::HAZARD_FIRE) {
                $buckets[$key]['fire_count']++;
            }

            foreach ($operation->signups as $signup) {
                $attendance = $signup->attendance;
                if (! $attendance) {
                    continue;
                }

                $buckets[$key]['confirmed_attendances']++;
                $buckets[$key]['total_confirmed_hours'] = round(
                    $buckets[$key]['total_confirmed_hours'] + (float) ($attendance->hours() ?? 0),
                    2,
                );
            }
        }

        return array_values($buckets);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildSkillGaps(?string $hazardType): array
    {
        $skills = Skill::query()
            ->withCount([
                'users as available_volunteers' => function (Builder $q): void {
                    $q->where('users.role', User::ROLE_VOLUNTEER)
                        ->where('users.status', User::STATUS_APPROVED)
                        ->where('users.is_active', true)
                        ->whereNull('users.archived_at')
                        ->whereNull('users.deleted_at')
                        ->whereHas('volunteerProfile', function (Builder $p): void {
                            $p->where('availability', VolunteerProfile::AVAILABILITY_AVAILABLE);
                        });
                },
            ])
            ->orderBy('id')
            ->get();

        $upcomingOperations = Operation::query()
            ->whereNull('archived_at')
            ->where('status', Operation::STATUS_SCHEDULED)
            ->where('ends_at', '>', now())
            ->when($hazardType !== null, fn (Builder $q) => $q->where('hazard_type', $hazardType))
            ->with('skills:id')
            ->withCount(['activeSignups as signed_up_count'])
            ->get();

        $requiredSlotsBySkill = [];
        foreach ($upcomingOperations as $operation) {
            $remaining = max(0, (int) $operation->volunteer_slots - (int) $operation->signed_up_count);
            foreach ($operation->skills as $skill) {
                $requiredSlotsBySkill[$skill->id] = ($requiredSlotsBySkill[$skill->id] ?? 0) + $remaining;
            }
        }

        return $skills->map(function (Skill $skill) use ($requiredSlotsBySkill): array {
            $available = (int) $skill->available_volunteers;
            $required = (int) ($requiredSlotsBySkill[$skill->id] ?? 0);
            $gap = max(0, $required - $available);

            $status = 'ok';
            if ($gap > 0) {
                $status = 'shortage';
            } elseif ($required > 0 && $available <= $required + 2) {
                $status = 'tight';
            }

            return [
                'skill_id' => $skill->id,
                'skill_name' => $skill->name,
                'category' => $skill->category,
                'available_volunteers' => $available,
                'upcoming_required_slots' => $required,
                'gap' => $gap,
                'status' => $status,
            ];
        })->values()->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildZoneActivity(?string $hazardType): array
    {
        $operations = Operation::query()
            ->whereNull('archived_at')
            ->whereNotNull('zone_code')
            ->when($hazardType !== null, fn (Builder $q) => $q->where('hazard_type', $hazardType))
            ->withCount([
                'signups as confirmed_attendances' => function (Builder $q): void {
                    $q->whereHas('attendance', fn (Builder $a) => $a->where('status', Attendance::STATUS_CONFIRMED));
                },
            ])
            ->get();

        $grouped = $operations->groupBy('zone_code');
        $now = now();

        return collect((array) config('zones.santolan', []))
            ->map(function (array $zone) use ($grouped, $now): array {
                $code = (string) ($zone['code'] ?? '');
                $zoneOps = $grouped->get($code, collect());

                $upcomingCount = $zoneOps->filter(
                    static fn (Operation $op): bool => $op->status === Operation::STATUS_SCHEDULED && $op->ends_at?->gt($now)
                )->count();

                return [
                    'zone_code' => $code,
                    'zone_name' => (string) ($zone['name'] ?? $code),
                    'operations_count' => $zoneOps->count(),
                    'upcoming_operations_count' => $upcomingCount,
                    'confirmed_attendances' => (int) $zoneOps->sum('confirmed_attendances'),
                ];
            })
            ->values()
            ->all();
    }
}
