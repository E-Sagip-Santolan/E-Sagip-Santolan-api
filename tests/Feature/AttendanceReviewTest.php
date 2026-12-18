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

class AttendanceReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-30 00:00:00', 'Asia/Manila'));
    }

    public function test_admin_confirms_pending_attendance_and_logs_the_action(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$attendance, $volunteer, $operation] = $this->createAttendance();

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.31'])
            ->postJson("/api/attendance/{$attendance->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.id', $attendance->id)
            ->assertJsonPath('data.user_id', $volunteer->id)
            ->assertJsonPath('data.operation_id', $operation->id)
            ->assertJsonPath('data.status', Attendance::STATUS_CONFIRMED)
            ->assertJsonPath('data.confirmed_by', $admin->id)
            ->assertJsonPath('data.confirmed_at', '2026-11-30T00:00:00+08:00')
            ->assertJsonPath('data.hours', 2)
            ->assertJsonPath('message', 'Attendance confirmed.');

        $this->assertDatabaseHas('attendance', [
            'id' => $attendance->id,
            'status' => Attendance::STATUS_CONFIRMED,
            'confirmed_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'attendance_confirmed',
            'module' => 'Attendance',
            'details' => "attendance_id={$attendance->id}, volunteer_id={$volunteer->id}, operation_id={$operation->id}",
            'ip_address' => '203.0.113.31',
        ]);
    }

    public function test_confirming_checkout_restores_volunteer_availability_when_no_other_active_operation_exists(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$attendance, $volunteer] = $this->createAttendance();
        $profile = VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/attendance/{$attendance->id}/confirm")
            ->assertOk();

        $this->assertSame(VolunteerProfile::AVAILABILITY_AVAILABLE, $profile->fresh()->availability);
    }

    public function test_confirming_checkout_keeps_on_operation_when_another_active_operation_exists(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$attendance, $volunteer] = $this->createAttendance();
        $profile = VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ]);
        $nextStart = Carbon::parse('2026-12-11 08:00:00', 'Asia/Manila')->utc();
        $otherOperation = Operation::create([
            'title' => 'Follow-up Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $nextStart,
            'ends_at' => $nextStart->copy()->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
        $otherOperation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/attendance/{$attendance->id}/confirm")
            ->assertOk();

        $this->assertSame(VolunteerProfile::AVAILABILITY_ON_OPERATION, $profile->fresh()->availability);
    }

    public function test_admin_rejects_pending_attendance_without_storing_reviewer(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$attendance, $volunteer, $operation] = $this->createAttendance();

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.32'])
            ->postJson("/api/attendance/{$attendance->id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', Attendance::STATUS_REJECTED)
            ->assertJsonPath('data.confirmed_by', null)
            ->assertJsonPath('data.confirmed_at', null)
            ->assertJsonPath('message', 'Attendance rejected.');

        $this->assertDatabaseHas('attendance', [
            'id' => $attendance->id,
            'status' => Attendance::STATUS_REJECTED,
            'confirmed_by' => null,
            'confirmed_at' => null,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'attendance_rejected',
            'module' => 'Attendance',
            'details' => "attendance_id={$attendance->id}, volunteer_id={$volunteer->id}, operation_id={$operation->id}",
            'ip_address' => '203.0.113.32',
        ]);
    }

    public function test_superadmin_can_confirm_and_reject_attendance(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        [$toConfirm] = $this->createAttendance();
        [$toReject] = $this->createAttendance();

        $this->actingAs($superadmin)
            ->postJson("/api/attendance/{$toConfirm->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Attendance::STATUS_CONFIRMED);

        $this->postJson("/api/attendance/{$toReject->id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', Attendance::STATUS_REJECTED);
    }

    public function test_both_review_routes_require_authentication(): void
    {
        [$attendance] = $this->createAttendance();

        $this->postJson("/api/attendance/{$attendance->id}/confirm")->assertUnauthorized();
        $this->postJson("/api/attendance/{$attendance->id}/reject")->assertUnauthorized();
    }

    public function test_both_review_routes_forbid_volunteers_disabled_admins_and_admins_without_permission(): void
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledAdmin = $this->createAdminWithAttendancePermission(['is_active' => false]);
        $adminWithoutPermission = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $adminWithoutPermission->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);

        foreach ([$volunteer, $disabledAdmin, $adminWithoutPermission] as $user) {
            [$confirmAttendance] = $this->createAttendance();
            [$rejectAttendance] = $this->createAttendance();

            $this->actingAs($user)
                ->postJson("/api/attendance/{$confirmAttendance->id}/confirm")
                ->assertForbidden();

            $this->postJson("/api/attendance/{$rejectAttendance->id}/reject")
                ->assertForbidden();
        }
    }

    public function test_both_review_routes_return_not_found_for_unknown_attendance(): void
    {
        $admin = $this->createAdminWithAttendancePermission();

        $this->actingAs($admin)
            ->postJson('/api/attendance/99999/confirm')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);

        $this->postJson('/api/attendance/99999/reject')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);
    }

    public function test_both_review_routes_conflict_for_non_pending_records_and_second_confirm(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        $statuses = [
            Attendance::STATUS_CONFIRMED,
            Attendance::STATUS_REJECTED,
            Attendance::STATUS_ABSENT,
        ];

        foreach ($statuses as $status) {
            [$attendance] = $this->createAttendance($status);

            $this->actingAs($admin)
                ->postJson("/api/attendance/{$attendance->id}/confirm")
                ->assertStatus(409)
                ->assertExactJson(['message' => 'Only pending attendance records can be confirmed.']);

            $this->postJson("/api/attendance/{$attendance->id}/reject")
                ->assertStatus(409)
                ->assertExactJson(['message' => 'Only pending attendance records can be rejected.']);
        }

        [$pendingAttendance] = $this->createAttendance();
        $this->postJson("/api/attendance/{$pendingAttendance->id}/confirm")->assertOk();
        $this->postJson("/api/attendance/{$pendingAttendance->id}/confirm")
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Only pending attendance records can be confirmed.']);
    }

    public function test_confirm_returns_409_when_volunteer_has_not_checked_out_yet(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$openAttendance] = $this->createAttendance(Attendance::STATUS_PENDING, withCheckout: false);

        $this->actingAs($admin)
            ->postJson("/api/attendance/{$openAttendance->id}/confirm")
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'Volunteer has not checked out yet. Use Release & Confirm Early (manual attendance) instead.',
            ]);

        $this->assertSame(Attendance::STATUS_PENDING, $openAttendance->fresh()->status);

        // Rejecting an open check-in remains allowed.
        $this->postJson("/api/attendance/{$openAttendance->id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', Attendance::STATUS_REJECTED);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createAdminWithAttendancePermission(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::ATTENDANCE_CONFIRMATION,
        ]);

        return $admin;
    }

    /**
     * @return array{Attendance, User, Operation}
     */
    private function createAttendance(string $status = Attendance::STATUS_PENDING, bool $withCheckout = true): array
    {
        $operationStart = Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc();
        $operation = Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $operationStart,
            'ends_at' => $operationStart->copy()->addHours(8),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
        $volunteer = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => 'signed_up',
            'created_at' => now(),
        ]);
        $attendance = Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => now(),
            'checkout_at' => $withCheckout ? now()->addHours(2) : null,
            'status' => $status,
            'source' => Attendance::SOURCE_APP,
        ]);

        return [$attendance, $volunteer, $operation];
    }
}
