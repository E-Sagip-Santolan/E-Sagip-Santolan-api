<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-01T02:00:00Z'));
    }

    public function test_active_admin_gets_dashboard_counts_and_bounded_ordered_lists(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN);
        $activeVolunteer = $this->createUser(
            User::ROLE_VOLUNTEER,
            User::STATUS_APPROVED,
        );
        $inactiveVolunteer = $this->createUser(
            User::ROLE_VOLUNTEER,
            User::STATUS_APPROVED,
            false,
        );
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $firstPending = null;
        $pendingIds = [];

        for ($index = 0; $index < 7; $index++) {
            $volunteer = $this->createUser(User::ROLE_VOLUNTEER, User::STATUS_PENDING);
            $pendingIds[] = $volunteer->id;
            $createdAt = Carbon::parse('2026-11-25 08:00:00', 'Asia/Manila')
                ->addDays($index)
                ->utc();
            $volunteer->forceFill(['created_at' => $createdAt])->save();

            if ($index === 0) {
                $firstPending = $volunteer;
                $volunteer->skills()->attach($skill->id);
            }
        }

        $now = Carbon::now('UTC');
        $operations = [];
        for ($index = 0; $index < 7; $index++) {
            $startsAt = $index === 0
                ? $now->copy()->subHour()
                : $now->copy()->addHours($index);
            $operation = $this->createOperation(
                'Operation '.$index,
                $startsAt,
                $now->copy()->addHours(8 + $index),
            );
            $operations[] = $operation;
        }

        $endedOperation = $this->createOperation(
            'Ended operation',
            $now->copy()->subHours(3),
            $now->copy()->subHour(),
        );
        $cancelledOperation = $this->createOperation(
            'Cancelled operation',
            $now->copy()->addHour(),
            $now->copy()->addHours(3),
            Operation::STATUS_CANCELLED,
        );

        $signup = $operations[0]->signups()->create([
            'user_id' => $activeVolunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);
        Attendance::create([
            'signup_id' => $signup->id,
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $anotherSignup = $endedOperation->signups()->create([
            'user_id' => $inactiveVolunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);
        Attendance::create([
            'signup_id' => $anotherSignup->id,
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/dashboard')->assertOk();

        $response->assertJsonPath('message', 'OK')
            ->assertJsonPath('data.active_volunteers', 1)
            ->assertJsonPath('data.active_operations', 7)
            ->assertJsonPath('data.pending_approvals', 7)
            ->assertJsonPath('data.confirmed_attendance', 2)
            ->assertJsonPath('data.operation_readiness.0.id', $operations[0]->id)
            ->assertJsonPath('data.operation_readiness.0.signed_up_count', 1)
            ->assertJsonPath('data.operation_readiness.0.volunteer_slots', 10)
            ->assertJsonPath('data.operations_status.0.display_status', Operation::DISPLAY_ONGOING)
            ->assertJsonPath('data.approval_queue.0.id', $firstPending->id)
            ->assertJsonPath('data.approval_queue.0.skills.0.id', $skill->id)
            ->assertJsonPath('data.approval_queue.0.skills.0.name', 'First Aid')
            ->assertJsonPath('data.approval_queue.0.skills.0.category', 'Medical');

        $this->assertCount(5, $response->json('data.operation_readiness'));
        $this->assertCount(5, $response->json('data.operations_status'));
        $this->assertCount(5, $response->json('data.approval_queue'));
        $this->assertSame(
            array_slice(array_map(fn (Operation $operation): int => $operation->id, $operations), 0, 5),
            array_column($response->json('data.operation_readiness'), 'id'),
        );
        $this->assertSame(
            array_slice(array_map(fn (Operation $operation): int => $operation->id, $operations), 0, 5),
            array_column($response->json('data.operations_status'), 'id'),
        );
        $this->assertSame(
            array_slice($pendingIds, 0, 5),
            array_column($response->json('data.approval_queue'), 'id'),
        );
        $this->assertSame(
            $firstPending->created_at->copy()->setTimezone('Asia/Manila')->toIso8601String(),
            $response->json('data.approval_queue.0.created_at'),
        );
        $this->assertSame(
            $operations[0]->starts_at->copy()->setTimezone('Asia/Manila')->toIso8601String(),
            $response->json('data.operations_status.0.starts_at'),
        );
    }

    public function test_dashboard_returns_only_the_latest_published_emergency_alert(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN);
        $this->createCommunityItem(
            'emergency_alert',
            'Older alert',
            'published',
            Carbon::parse('2026-11-29T08:00:00+08:00'),
        );
        $latestAlert = $this->createCommunityItem(
            'emergency_alert',
            'Latest alert',
            'published',
            Carbon::parse('2026-11-30T08:00:00+08:00'),
        );
        $this->createCommunityItem(
            'emergency_alert',
            'Draft alert',
            'draft',
            Carbon::parse('2026-12-01T08:00:00+08:00'),
        );
        $this->createCommunityItem(
            'emergency_alert',
            'Archived alert',
            'archived',
            Carbon::parse('2026-12-02T08:00:00+08:00'),
        );
        $this->createCommunityItem(
            'announcement',
            'Published announcement',
            'published',
            Carbon::parse('2026-12-03T08:00:00+08:00'),
        );

        $this->actingAs($admin)
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.latest_alert.id', $latestAlert)
            ->assertJsonPath('data.latest_alert.title', 'Latest alert')
            ->assertJsonPath('data.latest_alert.body', 'Body for Latest alert.')
            ->assertJsonPath(
                'data.latest_alert.published_at',
                '2026-11-30T08:00:00+08:00',
            );
    }

    public function test_superadmin_can_access_dashboard_when_no_published_alert_exists(): void
    {
        $superadmin = $this->createUser(User::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.latest_alert', null);
    }

    public function test_dashboard_requires_an_active_admin_or_superadmin(): void
    {
        $this->getJson('/api/admin/dashboard')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $volunteer = $this->createUser(User::ROLE_VOLUNTEER, User::STATUS_APPROVED);
        $this->actingAs($volunteer)
            ->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have access to this action.');

        $disabledAdmin = $this->createUser(User::ROLE_ADMIN, User::STATUS_APPROVED, false);
        $this->actingAs($disabledAdmin)
            ->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have access to this action.');
    }

    public function test_dashboard_consolidates_operation_and_volunteer_queries(): void
    {
        $admin = $this->createUser(User::ROLE_ADMIN);
        $pending = $this->createUser(User::ROLE_VOLUNTEER, User::STATUS_PENDING);
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $pending->skills()->attach($skill);

        $this->createOperation('Relief A', now()->subHour(), now()->addHours(3));

        $this->actingAs($admin);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.active_operations', 1)
            ->assertJsonPath('data.pending_approvals', 1);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Consolidated: topOperations (1) + approvalQueue (1) + skills eager-load (1)
        // + latestAlert (1) + volunteerCounts aggregate (1) + confirmedAttendance (1) = 6 queries.
        $this->assertLessThanOrEqual(6, $queryCount);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createUser(
        string $role,
        string $status = User::STATUS_APPROVED,
        bool $isActive = true,
    ): User {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
            'is_active' => $isActive,
        ]);
    }

    private function createOperation(
        string $title,
        Carbon $startsAt,
        Carbon $endsAt,
        string $status = Operation::STATUS_SCHEDULED,
    ): Operation {
        return Operation::create([
            'title' => $title,
            'description' => 'Dashboard test operation.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $startsAt->copy()->utc(),
            'ends_at' => $endsAt->copy()->utc(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
    }

    private function createCommunityItem(
        string $type,
        string $title,
        string $status,
        Carbon $publishedAt,
    ): int {
        return DB::table('community_items')->insertGetId([
            'type' => $type,
            'title' => $title,
            'body' => 'Body for '.$title.'.',
            'status' => $status,
            'published_at' => $publishedAt->copy()->utc(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
