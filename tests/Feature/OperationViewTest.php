<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationViewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00+08:00'));
    }

    public function test_admins_see_all_display_states_and_volunteers_only_see_open_operations(): void
    {
        $this->createOperation('Scheduled', 'scheduled');
        $this->createOperation('Ongoing', 'ongoing');
        $this->createOperation('Completed', 'completed');
        $this->createOperation('Cancelled', 'cancelled');

        $admin = $this->createAdminWithOperationPermission();
        $adminResponse = $this->actingAs($admin)->getJson('/api/operations')->assertOk();
        $this->assertEqualsCanonicalizing(
            ['scheduled', 'ongoing', 'completed', 'cancelled'],
            array_column($adminResponse->json('data'), 'display_status'),
        );
        $this->assertFalse($adminResponse->json('data.0.is_signed_up'));

        foreach (['scheduled', 'ongoing', 'completed', 'cancelled'] as $status) {
            $this->getJson('/api/operations?status='.$status)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.display_status', $status);
        }

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->actingAs($superadmin)->getJson('/api/operations')->assertOk()->assertJsonCount(4, 'data');

        $volunteer = $this->createVolunteer();
        $volunteerResponse = $this->actingAs($volunteer)->getJson('/api/operations')->assertOk();
        $this->assertEqualsCanonicalizing(
            ['scheduled', 'ongoing'],
            array_column($volunteerResponse->json('data'), 'display_status'),
        );
    }

    public function test_operation_list_filters_by_derived_status_skill_and_case_insensitive_search(): void
    {
        $firstAid = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $reliefSkill = Skill::create(['name' => 'Relief Packing', 'category' => 'Logistics']);

        $titleMatch = $this->createOperation('Flood Response Team');
        $descriptionMatch = $this->createOperation(
            'Community Support',
            'scheduled',
            'Santolan Hall',
            'Evacuation briefing starts here.',
        );
        $locationMatch = $this->createOperation(
            'Clean-Up Crew',
            'scheduled',
            'East Santolan Covered Court',
        );
        $skillMatch = $this->createOperation('Medical Assistance');
        $titleMatch->skills()->attach($reliefSkill);
        $descriptionMatch->skills()->attach($firstAid);
        $locationMatch->skills()->attach($reliefSkill);
        $skillMatch->skills()->attach($firstAid);
        $this->createOperation('Current Operation', 'ongoing');
        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)->getJson('/api/operations?status=ongoing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_status', 'ongoing');

        $this->getJson('/api/operations?skill='.$firstAid->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        foreach ([
            'FLOOD RESPONSE' => [$titleMatch->id],
            'EVACUATION BRIEFING' => [$descriptionMatch->id],
            'COVERED COURT' => [$locationMatch->id],
            'FIRST AID' => [$descriptionMatch->id, $skillMatch->id],
        ] as $term => $operationIds) {
            $response = $this->getJson('/api/operations?search='.urlencode($term))->assertOk();
            $this->assertEqualsCanonicalizing(
                $operationIds,
                array_column($response->json('data'), 'id'),
                "Unexpected results for search term [{$term}].",
            );
        }
    }

    public function test_operation_list_pagination_returns_contract_meta(): void
    {
        $this->createOperation('Operation One');
        $this->createOperation('Operation Two');
        $this->createOperation('Operation Three');

        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)->getJson('/api/operations?page=2&per_page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta', [
                'page' => 2,
                'per_page' => 2,
                'total' => 3,
                'last_page' => 2,
            ]);
    }

    public function test_operation_list_includes_signup_counts_capacity_and_requester_signup_state(): void
    {
        $volunteer = $this->createVolunteer();
        $otherVolunteer = $this->createVolunteer();
        $cancelledVolunteer = $this->createVolunteer();
        $fullOperation = $this->createOperation('Full Operation', 'scheduled', 'Santolan', null, 2);
        $emptyOperation = $this->createOperation('Open Operation', 'scheduled', 'Santolan', null, 5);

        $this->createSignup($fullOperation, $volunteer);
        $this->createSignup($fullOperation, $otherVolunteer);
        $this->createSignup($fullOperation, $cancelledVolunteer, Signup::STATUS_CANCELLED);

        $response = $this->actingAs($volunteer)->getJson('/api/operations')->assertOk();
        $fullItem = collect($response->json('data'))->firstWhere('id', $fullOperation->id);
        $emptyItem = collect($response->json('data'))->firstWhere('id', $emptyOperation->id);

        $this->assertSame(2, $fullItem['signed_up_count']);
        $this->assertSame(0, $fullItem['remaining_slots']);
        $this->assertTrue($fullItem['is_full']);
        $this->assertTrue($fullItem['is_signed_up']);
        $this->assertSame(0, $emptyItem['signed_up_count']);
        $this->assertSame(5, $emptyItem['remaining_slots']);
        $this->assertFalse($emptyItem['is_full']);
        $this->assertFalse($emptyItem['is_signed_up']);
    }

    public function test_operation_detail_includes_safety_reminder_fields(): void
    {
        $operation = $this->createOperation('Relief Operation');
        $volunteer = $this->createVolunteer();

        $this->actingAs($volunteer)->getJson("/api/operations/{$operation->id}")
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonPath('data.id', $operation->id)
            ->assertJsonPath('data.safety_reminder', $operation->safety_reminder)
            ->assertJsonPath('data.safety_reminder_version', '1.0');
    }

    public function test_operations_endpoints_return_401_without_authentication(): void
    {
        $this->getJson('/api/operations')->assertUnauthorized();
        $this->getJson('/api/operations/1')->assertUnauthorized();
    }

    public function test_operations_endpoints_return_403_for_unauthorized_or_disabled_accounts(): void
    {
        $pendingVolunteer = $this->createVolunteer(['status' => User::STATUS_PENDING]);
        $this->actingAs($pendingVolunteer)->getJson('/api/operations')->assertForbidden();

        $rejectedVolunteer = $this->createVolunteer(['status' => User::STATUS_REJECTED]);
        $this->actingAs($rejectedVolunteer)->getJson('/api/operations')->assertForbidden();

        $unauthorizedAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->actingAs($unauthorizedAdmin)->getJson('/api/operations')->assertForbidden();

        $disabledAdmin = $this->createAdminWithOperationPermission(['is_active' => false]);
        $this->actingAs($disabledAdmin)->getJson('/api/operations')->assertForbidden();

        $disabledVolunteer = $this->createVolunteer(['is_active' => false]);
        $this->actingAs($disabledVolunteer)->getJson('/api/operations')->assertForbidden();
    }

    public function test_volunteers_receive_404_for_missing_or_closed_operations(): void
    {
        $completed = $this->createOperation('Completed', 'completed');
        $cancelled = $this->createOperation('Cancelled', 'cancelled');
        $volunteer = $this->createVolunteer();

        $this->actingAs($volunteer)->getJson('/api/operations/99999')
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
        $this->getJson("/api/operations/{$completed->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
        $this->getJson("/api/operations/{$cancelled->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    public function test_operation_list_returns_422_for_invalid_filters(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)
            ->getJson('/api/operations?status=invalid&skill=99999&per_page=100')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The given data was invalid.')
            ->assertJsonValidationErrors(['status', 'skill', 'per_page']);
    }

    public function test_operation_list_sorts_by_priority_and_date_proximity(): void
    {
        // Create operations intentionally out of priority order so sorting is genuinely verified.
        $cancelledOlder = Operation::create([
            'title' => 'Cancelled Older',
            'description' => 'Older cancelled op.',
            'location' => 'Zone 1',
            'starts_at' => now()->copy()->addDays(1),
            'ends_at' => now()->copy()->addDays(1)->addHours(2),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_CANCELLED,
            'updated_at' => now()->copy()->subHours(5),
        ]);
        $cancelledNewer = Operation::create([
            'title' => 'Cancelled Newer',
            'description' => 'Newer cancelled op.',
            'location' => 'Zone 2',
            'starts_at' => now()->copy()->addDays(2),
            'ends_at' => now()->copy()->addDays(2)->addHours(2),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_CANCELLED,
            'updated_at' => now()->copy()->subHour(),
        ]);
        // Force distinct updated_at values since Eloquent sets updated_at = now() on insert.
        Operation::whereKey($cancelledOlder->id)->update(['updated_at' => now()->copy()->subHours(5)]);
        Operation::whereKey($cancelledNewer->id)->update(['updated_at' => now()->copy()->subHour()]);

        $completedOlder = Operation::create([
            'title' => 'Completed Older',
            'description' => 'Finished yesterday.',
            'location' => 'Zone 1',
            'starts_at' => now()->copy()->subDays(2),
            'ends_at' => now()->copy()->subDay(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_COMPLETED,
        ]);
        $completedRecent = Operation::create([
            'title' => 'Completed Recent',
            'description' => 'Naturally ended 30 minutes ago.',
            'location' => 'Zone 1',
            'starts_at' => now()->copy()->subHours(3),
            'ends_at' => now()->copy()->subMinutes(30),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);

        $scheduledLater = Operation::create([
            'title' => 'Scheduled Later',
            'description' => 'Starts in 3 days.',
            'location' => 'Zone 3',
            'starts_at' => now()->copy()->addDays(3),
            'ends_at' => now()->copy()->addDays(3)->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
        $scheduledSoon = Operation::create([
            'title' => 'Scheduled Soon',
            'description' => 'Starts in 2 hours.',
            'location' => 'Zone 3',
            'starts_at' => now()->copy()->addHours(2),
            'ends_at' => now()->copy()->addHours(5),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);

        $ongoingLaterEnd = Operation::create([
            'title' => 'Ongoing Ends Later',
            'description' => 'Running now, ends in 4 hours.',
            'location' => 'Covered Court',
            'starts_at' => now()->copy()->subHours(2),
            'ends_at' => now()->copy()->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
        $ongoingSoonEnd = Operation::create([
            'title' => 'Ongoing Ends Soon',
            'description' => 'Running now, ends in 1 hour.',
            'location' => 'Covered Court',
            'starts_at' => now()->copy()->subHour(),
            'ends_at' => now()->copy()->addHour(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);

        $admin = $this->createAdminWithOperationPermission();
        $adminResponse = $this->actingAs($admin)->getJson('/api/operations')->assertOk();

        $this->assertSame(
            [
                $ongoingSoonEnd->id,
                $ongoingLaterEnd->id,
                $scheduledSoon->id,
                $scheduledLater->id,
                $completedRecent->id,
                $completedOlder->id,
                $cancelledNewer->id,
                $cancelledOlder->id,
            ],
            array_column($adminResponse->json('data'), 'id'),
        );

        // Volunteers should see only ongoing then scheduled in the same priority order.
        $volunteer = $this->createVolunteer();
        $volunteerResponse = $this->actingAs($volunteer)->getJson('/api/operations')->assertOk();

        $this->assertSame(
            [
                $ongoingSoonEnd->id,
                $ongoingLaterEnd->id,
                $scheduledSoon->id,
                $scheduledLater->id,
            ],
            array_column($volunteerResponse->json('data'), 'id'),
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(
        string $title,
        string $displayStatus = 'scheduled',
        string $location = 'Santolan Multi-Purpose Hall',
        ?string $description = null,
        int $volunteerSlots = 10,
    ): Operation {
        $startsAt = now()->copy()->addHours(2);
        $endsAt = $startsAt->copy()->addHours(4);
        $status = Operation::STATUS_SCHEDULED;

        if ($displayStatus === 'ongoing') {
            $startsAt = now()->copy()->subHour();
            $endsAt = now()->copy()->addHours(3);
        } elseif ($displayStatus === 'completed') {
            $startsAt = now()->copy()->subHours(6);
            $endsAt = now()->copy()->subHours(2);
        } elseif ($displayStatus === 'cancelled') {
            $status = Operation::STATUS_CANCELLED;
        }

        return Operation::create([
            'title' => $title,
            'description' => $description ?? 'Operation details for '.$title.'.',
            'location' => $location,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'volunteer_slots' => $volunteerSlots,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
    }

    private function createAdminWithOperationPermission(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);

        return $admin;
    }

    private function createVolunteer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
    }

    private function createSignup(Operation $operation, User $volunteer, string $status = Signup::STATUS_SIGNED_UP): Signup
    {
        return $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => $status,
            'created_at' => now(),
        ]);
    }
}
