<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TopsisVolunteerMatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_recommended_volunteers_ranks_by_locked_topsis_criteria_and_excludes_ineligible_users(): void
    {
        $admin = $this->createOperationAdmin();
        $firstAid = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $logistics = Skill::create(['name' => 'Logistics', 'category' => 'Relief']);

        $targetStart = Carbon::parse('2026-12-13 08:00:00', 'Asia/Manila')->utc();
        $targetOp = $this->createOperation([
            'title' => 'Ilaya Flood Relief',
            'location' => 'Ilaya / Barangay Proper',
            'zone_code' => 'ilaya',
            'starts_at' => $targetStart,
            'ends_at' => $targetStart->copy()->addHours(4),
        ]);
        $targetOp->skills()->sync([$firstAid->id, $logistics->id]);

        // 1. Proven ideal match: both skills, same zone (Ilaya), 100% reliability (1/1 confirmed, 2h), available.
        $proven = $this->createVolunteerWithProfile('Proven Volunteer', 'Ilaya / Barangay Proper', 'available', [
            $firstAid->id,
            $logistics->id,
        ]);
        $this->recordPastAttendance($proven, Attendance::STATUS_CONFIRMED, 2);

        // 2. New volunteer baseline: both skills, same zone, 0 past sign-ups (0.5 neutral reliability), 0 recent hours.
        $newcomer = $this->createVolunteerWithProfile('New Volunteer', 'Ilaya / Barangay Proper', 'available', [
            $firstAid->id,
            $logistics->id,
        ]);

        // 3. Partial skill & farther zone (Sitio Tawiran), 1 of 2 skills -> triggers skill_gap_warning.
        $partial = $this->createVolunteerWithProfile('Partial Volunteer', 'Sitio Tawiran', 'available', [
            $firstAid->id,
        ]);

        // 4. Unavailable & unskilled with past absent record: 0 skills, 0.0 reliability, 0.0 workload_fatigue.
        $unavailable = $this->createVolunteerWithProfile('Unavailable Volunteer', 'Sitio Tawiran', 'unavailable', []);
        $this->recordPastAttendance($unavailable, Attendance::STATUS_ABSENT, 0);

        // Ineligible volunteers that must NOT appear in recommendations:
        $alreadyJoined = $this->createVolunteerWithProfile('Already Joined', 'Ilaya', 'available', [$firstAid->id]);
        Signup::create([
            'operation_id' => $targetOp->id,
            'user_id' => $alreadyJoined->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        $pending = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        $archived = $this->createVolunteerWithProfile('Archived Volunteer', 'Ilaya', 'available', [$firstAid->id]);
        $archived->forceFill(['archived_at' => now(), 'is_active' => false])->save();

        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/operations/{$targetOp->id}/recommended-volunteers")
            ->assertOk()
            ->assertJsonPath('meta.operation_id', $targetOp->id)
            ->assertJsonPath('meta.algorithm', 'TOPSIS')
            ->assertJsonPath('meta.weights.skill_match', 0.4)
            ->assertJsonPath('meta.weights.zone_proximity', 0.25)
            ->assertJsonPath('meta.weights.reliability', 0.2)
            ->assertJsonPath('meta.weights.workload_fatigue', 0.15)
            ->assertJsonPath('meta.total_candidates', 4)
            ->assertJsonCount(4, 'data');

        $ids = collect($response->json('data'))->pluck('user_id')->all();

        $this->assertSame([$proven->id, $newcomer->id, $partial->id, $unavailable->id], $ids);
        $this->assertNotContains($alreadyJoined->id, $ids);
        $this->assertNotContains($pending->id, $ids);
        $this->assertNotContains($archived->id, $ids);

        // Verify locked Handoff fields on #1, #2, #3, and #4.
        $response->assertJsonPath('data.0.rank', 1)
            ->assertJsonPath('data.0.skill_gap_warning', null)
            ->assertJsonPath('data.0.criteria_scores.skill_match', 1)
            ->assertJsonPath('data.0.criteria_scores.zone_proximity', 1)
            ->assertJsonPath('data.0.criteria_scores.reliability', 1)
            ->assertJsonMissingPath('data.0.birthdate')
            ->assertJsonMissingPath('data.0.id_document_data');

        // Newcomer gets 0.5 neutral reliability and 1.0 workload_fatigue (available + 0 active sign-ups + 0 hours).
        $response->assertJsonPath('data.1.criteria_scores.reliability', 0.5)
            ->assertJsonPath('data.1.criteria_scores.workload_fatigue', 1);

        // Partial volunteer exposes human-readable skill_gap_warning.
        $response->assertJsonPath('data.2.skill_gap_warning', 'Missing required skills: Logistics');

        // Unavailable volunteer gets 0.0 workload_fatigue and 0.0 reliability.
        $response->assertJsonPath('data.3.criteria_scores.reliability', 0)
            ->assertJsonPath('data.3.criteria_scores.workload_fatigue', 0);

        $this->assertGreaterThan(
            $response->json('data.1.topsis_score'),
            $response->json('data.0.topsis_score'),
        );
    }

    public function test_unset_zone_uses_neutral_proximity_and_early_released_volunteer_is_not_conflicted(): void
    {
        $admin = $this->createOperationAdmin();
        $volunteer = $this->createVolunteerWithProfile('Released Volunteer', 'Unmapped Custom Street', 'available', []);

        $morningStart = Carbon::parse('2026-12-12 07:00:00', 'Asia/Manila')->utc();
        $morningOp = $this->createOperation([
            'zone_code' => null,
            'starts_at' => $morningStart,
            'ends_at' => $morningStart->copy()->addHours(6),
        ]);
        $signup = Signup::create([
            'operation_id' => $morningOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => $morningStart,
            'checkout_at' => $morningStart->copy()->addHours(2),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $afternoonOp = $this->createOperation([
            'zone_code' => null,
            'starts_at' => Carbon::parse('2026-12-12 14:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-12 18:00:00', 'Asia/Manila')->utc(),
        ]);

        Sanctum::actingAs($admin);

        // Unset zone_code yields 0.5 neutral zone_proximity; early release clears conflict & upcoming count.
        $this->getJson("/api/operations/{$afternoonOp->id}/recommended-volunteers")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $volunteer->id)
            ->assertJsonPath('data.0.has_schedule_conflict', false)
            ->assertJsonPath('data.0.criteria_scores.zone_proximity', 0.5)
            ->assertJsonPath('data.0.distance_km', null);
    }

    public function test_volunteer_recommended_operations_feed_ranks_matching_open_missions_and_filters(): void
    {
        $firstAid = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $fireCleanup = Skill::create(['name' => 'Debris Clearing', 'category' => 'Field']);

        $volunteer = $this->createVolunteerWithProfile(
            'Maria Santos',
            'Concepcion',
            'available',
            [$firstAid->id],
        );

        // Best match: requires First Aid, right in Concepcion, no date conflict.
        $bestOp = $this->createOperation([
            'title' => 'Concepcion Medical Relief',
            'location' => 'Concepcion',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_RELIEF_DISTRIBUTION,
            'zone_code' => 'concepcion',
            'starts_at' => Carbon::parse('2026-12-14 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-14 11:00:00', 'Asia/Manila')->utc(),
        ]);
        $bestOp->skills()->sync([$firstAid->id]);

        // Lower match: requires Debris Clearing (unmatched skill), farther zone (Sitio Tawiran), fire hazard.
        $lowerOp = $this->createOperation([
            'title' => 'Tawiran Post-Fire Cleanup',
            'location' => 'Sitio Tawiran',
            'hazard_type' => Operation::HAZARD_FIRE,
            'category' => Operation::CATEGORY_POST_FIRE_CLEANUP,
            'zone_code' => 'tawiran',
            'starts_at' => Carbon::parse('2026-12-15 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-15 14:00:00', 'Asia/Manila')->utc(),
        ]);
        $lowerOp->skills()->sync([$fireCleanup->id]);

        // Excluded: full operation (1/1 slot taken by someone else).
        $otherVolunteer = $this->createVolunteerWithProfile('Other', 'Ilaya', 'available', []);
        $fullOp = $this->createOperation([
            'title' => 'Full Operation',
            'volunteer_slots' => 1,
            'starts_at' => Carbon::parse('2026-12-16 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-16 12:00:00', 'Asia/Manila')->utc(),
        ]);
        Signup::create([
            'operation_id' => $fullOp->id,
            'user_id' => $otherVolunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        // Excluded: operation already joined by this volunteer.
        $joinedOp = $this->createOperation([
            'title' => 'Already Joined Operation',
            'starts_at' => Carbon::parse('2026-12-17 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-17 12:00:00', 'Asia/Manila')->utc(),
        ]);
        Signup::create([
            'operation_id' => $joinedOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        Sanctum::actingAs($volunteer);

        $response = $this->getJson('/api/operations/recommended')
            ->assertOk()
            ->assertJsonPath('meta.algorithm', 'TOPSIS')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $bestOp->id)
            ->assertJsonPath('data.0.rank', 1)
            ->assertJsonPath('data.0.skill_gap_warning', null)
            ->assertJsonPath('data.1.id', $lowerOp->id)
            ->assertJsonPath('data.1.rank', 2)
            ->assertJsonPath('data.1.skill_gap_warning', 'Missing required skills: Debris Clearing');

        $this->assertGreaterThan(
            $response->json('data.1.match_percent'),
            $response->json('data.0.match_percent'),
        );

        // Filter by hazard_type=fire returns only the fire mission.
        $this->getJson('/api/operations/recommended?hazard_type=fire')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $lowerOp->id);
    }

    public function test_recommendation_endpoints_enforce_authentication_permissions_and_validation(): void
    {
        $op = $this->createOperation([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(4),
        ]);

        // Unauthenticated -> 401.
        $this->getJson("/api/operations/{$op->id}/recommended-volunteers")->assertUnauthorized();
        $this->getJson('/api/operations/recommended')->assertUnauthorized();

        // Approved volunteer -> 403 on admin endpoint.
        $volunteer = $this->createVolunteerWithProfile('Vol', 'Ilaya', 'available', []);
        Sanctum::actingAs($volunteer);
        $this->getJson("/api/operations/{$op->id}/recommended-volunteers")->assertForbidden();
        $this->getJson('/api/operations/recommended?limit=51')->assertUnprocessable();

        // Admin without operation_management -> 403 on admin endpoint and 403 on volunteer feed.
        $unprivilegedAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($unprivilegedAdmin);
        $this->getJson("/api/operations/{$op->id}/recommended-volunteers")->assertForbidden();
        $this->getJson('/api/operations/recommended')->assertForbidden();

        // Operation admin -> 404 on unknown operation and 422 on invalid limit.
        $opAdmin = $this->createOperationAdmin();
        Sanctum::actingAs($opAdmin);
        $this->getJson('/api/operations/999999/recommended-volunteers')->assertNotFound();
        $this->getJson("/api/operations/{$op->id}/recommended-volunteers?limit=51")->assertUnprocessable();
    }

    private function createOperationAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);

        return $admin;
    }

    /**
     * @param  array<int, int>  $skillIds
     */
    private function createVolunteerWithProfile(
        string $name,
        string $addressArea,
        string $availability,
        array $skillIds,
    ): User {
        $user = User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        VolunteerProfile::create([
            'user_id' => $user->id,
            'contact_number' => '09171234567',
            'address_area' => $addressArea,
            'birthdate' => '1998-05-15',
            'is_resident' => true,
            'availability' => $availability,
        ]);

        if ($skillIds !== []) {
            $user->skills()->sync($skillIds);
        }

        return $user;
    }

    private function recordPastAttendance(User $volunteer, string $attendanceStatus, int $hours): void
    {
        $start = now()->subDays(5);
        $op = $this->createOperation([
            'title' => 'Past Completed Mission '.uniqid(),
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(max(1, $hours)),
            'status' => Operation::STATUS_COMPLETED,
        ]);

        $signup = Signup::create([
            'operation_id' => $op->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => $start->copy()->subDay(),
        ]);

        Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => $hours > 0 ? $start : null,
            'checkout_at' => $hours > 0 ? $start->copy()->addHours($hours) : null,
            'status' => $attendanceStatus,
            'source' => Attendance::SOURCE_APP,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOperation(array $overrides = []): Operation
    {
        return Operation::create(array_merge([
            'title' => 'Santolan Flood Relief',
            'description' => 'Post-flood recovery support.',
            'location' => 'Santolan Covered Court',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_POST_FLOOD_DEBRIS,
            'zone_code' => 'santolan_covered_court',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(4),
            'volunteer_slots' => 10,
            'checkin_code' => '482910',
            'safety_reminder' => 'Wear boots and gloves.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ], $overrides));
    }
}
