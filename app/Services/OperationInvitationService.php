<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VolunteerProfile;
use Illuminate\Database\Eloquent\Builder;

class OperationInvitationService
{
    public function __construct(
        private readonly TopsisVolunteerMatcher $matcher,
    ) {}

    /**
     * Automatically pre-assign/invite top TOPSIS-matched volunteers up to remaining slots.
     * When the operation specifies required skills, only volunteers matching at least one
     * required skill and having no same-day conflict are auto-invited.
     *
     * @return array<int, int>
     */
    public function autoInviteTopMatches(Operation $operation, ?User $actor = null, bool $requireSkillWhenPresent = true): array
    {
        $operation->loadMissing('skills');

        $signedUpCount = $operation->activeSignups()->count();
        $alreadyInvitedCount = $operation->signups()->where('status', Signup::STATUS_INVITED)->count();
        $targetSlots = max(0, (int) $operation->volunteer_slots - $signedUpCount - $alreadyInvitedCount);

        if ($targetSlots === 0) {
            return [];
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
                    ->whereIn('status', [
                        Signup::STATUS_SIGNED_UP,
                        Signup::STATUS_INVITED,
                        Signup::STATUS_DECLINED,
                    ]);
            })
            ->with(['volunteerProfile', 'skills'])
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        $ranked = $this->matcher->rankVolunteersForOperation($operation, $candidates);
        $hasRequiredSkills = $operation->skills->isNotEmpty();

        $selectedIds = [];

        foreach ($ranked as $entry) {
            if (count($selectedIds) >= $targetSlots) {
                break;
            }

            /** @var User $candidate */
            $candidate = $entry['user'];
            $availability = $candidate->volunteerProfile?->availability ?? VolunteerProfile::AVAILABILITY_AVAILABLE;

            if ($availability === VolunteerProfile::AVAILABILITY_UNAVAILABLE || $entry['has_schedule_conflict']) {
                continue;
            }

            if ($requireSkillWhenPresent && $hasRequiredSkills && (float) $entry['criteria_scores']['skill_match'] <= 0.0) {
                continue;
            }

            $selectedIds[] = (int) $candidate->id;
        }

        if ($selectedIds === []) {
            return [];
        }

        return $this->inviteUsers($operation, $selectedIds, $actor);
    }

    /**
     * Invite a specific list of eligible volunteer IDs to a scheduled future operation
     * and dispatch in-app notifications.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, int>
     */
    public function inviteUsers(Operation $operation, array $userIds, ?User $actor = null): array
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($uniqueIds === []) {
            return [];
        }

        $operation->loadMissing('skills');

        $eligibleUsers = User::query()
            ->whereIn('id', $uniqueIds)
            ->where('role', User::ROLE_VOLUNTEER)
            ->where('status', User::STATUS_APPROVED)
            ->where('is_active', true)
            ->whereNull('archived_at')
            ->whereNull('deleted_at')
            ->whereNull('anonymized_at')
            ->get()
            ->keyBy('id');

        $existingSignups = Signup::query()
            ->where('operation_id', $operation->id)
            ->whereIn('user_id', $eligibleUsers->keys())
            ->get()
            ->keyBy('user_id');

        $invitedIds = [];
        $now = now();
        $scheduleLabel = $operation->starts_at
            ? $operation->starts_at->copy()->setTimezone('Asia/Manila')->format('M j, Y g:i A')
            : 'Upcoming schedule';
        $skillNames = $operation->skills->pluck('name')->all();

        $bullets = [
            "Location: {$operation->location}",
            "Schedule: {$scheduleLabel}",
        ];
        if ($skillNames !== []) {
            $bullets[] = 'Matched Skills: '.implode(', ', $skillNames);
        }

        foreach ($uniqueIds as $uid) {
            if (! $eligibleUsers->has($uid)) {
                continue;
            }

            /** @var Signup|null $existing */
            $existing = $existingSignups->get($uid);

            if ($existing && in_array($existing->status, [Signup::STATUS_SIGNED_UP, Signup::STATUS_INVITED], true)) {
                continue;
            }

            if ($existing) {
                $existing->update([
                    'status' => Signup::STATUS_INVITED,
                    'created_at' => $now,
                ]);
            } else {
                Signup::create([
                    'operation_id' => $operation->id,
                    'user_id' => $uid,
                    'status' => Signup::STATUS_INVITED,
                    'created_at' => $now,
                ]);
            }

            UserNotification::create([
                'user_id' => $uid,
                'type' => UserNotification::TYPE_OPERATION_INVITATION,
                'title' => "Recommended Operation Assignment: {$operation->title}",
                'body' => 'You were matched to this operation based on your volunteer profile and skills. Open E-Sagip to review the safety reminder and accept or decline.',
                'bullets' => $bullets,
                'created_at' => $now,
            ]);

            $invitedIds[] = $uid;
        }

        if ($invitedIds !== []) {
            ActivityLog::record(
                $actor?->id,
                'operation_volunteers_invited',
                'operations',
                "operation_id={$operation->id};count=".count($invitedIds),
                request()?->ip(),
            );
        }

        return $invitedIds;
    }
}
