<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila'));
    }

    public function test_admin_can_cancel_before_or_after_start_preserving_signups_and_syncing_availability(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        foreach ([
            ['starts_at' => '2026-11-29 12:00:00', 'expected_display_status' => Operation::STATUS_CANCELLED],
            ['starts_at' => '2026-11-29 09:00:00', 'expected_display_status' => Operation::STATUS_CANCELLED],
        ] as $case) {
            $volunteer = $this->createVolunteerWithProfile();
            $operation = $this->createOperation($case['starts_at']);
            $signup = $this->createSignup($operation, $volunteer);

            $this->actingAs($admin)
                ->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
                ->postJson("/api/operations/{$operation->id}/cancel")
                ->assertOk()
                ->assertExactJson([
                    'data' => [
                        'id' => $operation->id,
                        'status' => Operation::STATUS_CANCELLED,
                        'display_status' => $case['expected_display_status'],
                    ],
                    'message' => 'Operation cancelled.',
                ]);

            $this->assertSame(Signup::STATUS_SIGNED_UP, $signup->fresh()->status);
            $this->assertSame(
                VolunteerProfile::AVAILABILITY_AVAILABLE,
                $volunteer->volunteerProfile->fresh()->availability,
            );
            $this->assertDatabaseHas('activity_logs', [
                'user_id' => $admin->id,
                'action' => 'operation_cancelled',
                'module' => 'operations',
                'ip_address' => '203.0.113.20',
            ]);
        }
    }

    public function test_superadmin_can_complete_before_end_and_sync_availability(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        foreach ([
            ['starts_at' => '2026-11-29 12:00:00'],
            ['starts_at' => '2026-11-29 09:00:00'],
        ] as $case) {
            $volunteer = $this->createVolunteerWithProfile();
            $operation = $this->createOperation($case['starts_at']);
            $this->createSignup($operation, $volunteer);

            $this->actingAs($superadmin)
                ->withServerVariables(['REMOTE_ADDR' => '203.0.113.21'])
                ->postJson("/api/operations/{$operation->id}/complete")
                ->assertOk()
                ->assertExactJson([
                    'data' => [
                        'id' => $operation->id,
                        'status' => Operation::STATUS_COMPLETED,
                        'display_status' => Operation::STATUS_COMPLETED,
                        'absent_marked_count' => 1,
                    ],
                    'message' => 'Operation completed.',
                ]);

            $this->assertSame(
                VolunteerProfile::AVAILABILITY_AVAILABLE,
                $volunteer->volunteerProfile->fresh()->availability,
            );
            $this->assertDatabaseHas('activity_logs', [
                'user_id' => $superadmin->id,
                'action' => 'operation_completed',
                'module' => 'operations',
                'ip_address' => '203.0.113.21',
            ]);
        }
    }

    public function test_completion_marks_only_active_signups_without_attendance_absent(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $operation = $this->createOperation();

        $signups = [];
        for ($index = 0; $index < 5; $index++) {
            $volunteer = User::factory()->create([
                'role' => User::ROLE_VOLUNTEER,
                'status' => User::STATUS_APPROVED,
                'is_active' => true,
            ]);
            $signups[] = $this->createSignup($operation, $volunteer);
        }

        $this->createAttendance($signups[1], Attendance::STATUS_PENDING);
        $this->createAttendance($signups[2], Attendance::STATUS_CONFIRMED);
        $this->createAttendance($signups[3], Attendance::STATUS_REJECTED);
        $signups[4]->update(['status' => Signup::STATUS_CANCELLED]);

        $this->actingAs($admin)
            ->postJson("/api/operations/{$operation->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.absent_marked_count', 1);

        $this->assertDatabaseHas('attendance', [
            'signup_id' => $signups[0]->id,
            'status' => Attendance::STATUS_ABSENT,
            'source' => Attendance::SOURCE_APP,
            'checkin_at' => null,
            'checkout_at' => null,
        ]);
        $this->assertDatabaseHas('attendance', [
            'signup_id' => $signups[1]->id,
            'status' => Attendance::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('attendance', [
            'signup_id' => $signups[2]->id,
            'status' => Attendance::STATUS_CONFIRMED,
        ]);
        $this->assertDatabaseHas('attendance', [
            'signup_id' => $signups[3]->id,
            'status' => Attendance::STATUS_REJECTED,
        ]);
        $this->assertDatabaseHas('signups', [
            'id' => $signups[4]->id,
            'status' => Signup::STATUS_CANCELLED,
        ]);
        $this->assertDatabaseMissing('attendance', ['signup_id' => $signups[4]->id]);
    }

    public function test_cancel_and_complete_reject_the_opposite_terminal_status(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $completedOperation = $this->createOperation(
            status: Operation::STATUS_COMPLETED,
        );
        $cancelledOperation = $this->createOperation(
            status: Operation::STATUS_CANCELLED,
        );

        $this->actingAs($admin)
            ->postJson("/api/operations/{$completedOperation->id}/cancel")
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Completed operations cannot be cancelled.']);

        $this->postJson("/api/operations/{$cancelledOperation->id}/complete")
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Cancelled operations cannot be completed.']);

        $this->assertSame(Operation::STATUS_COMPLETED, $completedOperation->fresh()->status);
        $this->assertSame(Operation::STATUS_CANCELLED, $cancelledOperation->fresh()->status);
    }

    public function test_both_status_routes_require_authentication(): void
    {
        $operation = $this->createOperation();

        $this->postJson("/api/operations/{$operation->id}/cancel")->assertUnauthorized();
        $this->postJson("/api/operations/{$operation->id}/complete")->assertUnauthorized();
    }

    public function test_both_status_routes_forbid_volunteers_admins_without_permission_and_disabled_admins(): void
    {
        $operation = $this->createOperation();
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $adminWithoutPermission = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledAdmin = $this->createAdminWithOperationPermission(['is_active' => false]);

        foreach ([$volunteer, $adminWithoutPermission, $disabledAdmin] as $user) {
            $this->actingAs($user)
                ->postJson("/api/operations/{$operation->id}/cancel")
                ->assertForbidden();

            $this->postJson("/api/operations/{$operation->id}/complete")
                ->assertForbidden();
        }
    }

    public function test_both_status_routes_return_not_found_for_a_missing_operation(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)
            ->postJson('/api/operations/99999/cancel')
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');

        $this->postJson('/api/operations/99999/complete')
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(
        string $startsAt = '2026-11-29 12:00:00',
        string $status = Operation::STATUS_SCHEDULED,
    ): Operation {
        $start = Carbon::parse($startsAt, 'Asia/Manila')->utc();

        return Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(4),
            'volunteer_slots' => 5,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
    }

    private function createVolunteerWithProfile(): User
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ]);

        return $volunteer;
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

    private function createSignup(Operation $operation, User $volunteer): Signup
    {
        return $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
    }

    private function createAttendance(Signup $signup, string $status): Attendance
    {
        return Attendance::create([
            'signup_id' => $signup->id,
            'status' => $status,
            'source' => Attendance::SOURCE_APP,
        ]);
    }
}
