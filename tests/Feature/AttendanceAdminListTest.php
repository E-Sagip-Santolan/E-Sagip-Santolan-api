<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceAdminListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00+08:00'));
    }

    public function test_admin_list_returns_derived_hours_without_volunteer_contact_details(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        $operation = $this->createOperation('Community Relief Distribution');
        $volunteer = $this->createVolunteerWithProfile();
        $attendance = $this->createAttendance(
            $operation,
            $volunteer,
            Attendance::STATUS_CONFIRMED,
            '2026-12-10 08:05:00',
            '2026-12-10 12:35:00',
            $admin,
        );

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance')
            ->assertOk()
            ->assertJsonPath('data.0.id', $attendance->id)
            ->assertJsonPath('data.0.signup_id', $attendance->signup_id)
            ->assertJsonPath('data.0.operation_id', $operation->id)
            ->assertJsonPath('data.0.operation_title', 'Community Relief Distribution')
            ->assertJsonPath('data.0.user_id', $volunteer->id)
            ->assertJsonPath('data.0.volunteer_name', 'Juan Dela Cruz')
            ->assertJsonPath('data.0.checkin_at', '2026-12-10T08:05:00+08:00')
            ->assertJsonPath('data.0.checkout_at', '2026-12-10T12:35:00+08:00')
            ->assertJsonPath('data.0.status', Attendance::STATUS_CONFIRMED)
            ->assertJsonPath('data.0.source', Attendance::SOURCE_APP)
            ->assertJsonPath('data.0.hours', 4.5)
            ->assertJsonPath('data.0.confirmed_by', $admin->id)
            ->assertJsonPath('data.0.confirmed_at', '2026-11-29T10:00:00+08:00')
            ->assertJsonMissingPath('data.0.email')
            ->assertJsonMissingPath('data.0.contact_number')
            ->assertJsonMissingPath('data.0.address_area')
            ->assertJsonPath('counts', [
                'confirmed' => 1,
                'pending' => 0,
                'total' => 1,
            ]);
    }

    public function test_operation_and_status_filters_keep_counts_based_on_the_operation_only(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        $operation = $this->createOperation('Target Operation');
        $otherOperation = $this->createOperation('Other Operation');

        $this->createAttendance($operation, User::factory()->create(), Attendance::STATUS_CONFIRMED);
        $this->createAttendance($operation, User::factory()->create(), Attendance::STATUS_PENDING);
        $this->createAttendance($operation, User::factory()->create(), Attendance::STATUS_REJECTED);
        $this->createAttendance($operation, User::factory()->create(), Attendance::STATUS_ABSENT);
        $this->createAttendance($otherOperation, User::factory()->create(), Attendance::STATUS_PENDING);

        $this->actingAs($admin)
            ->getJson("/api/admin/attendance?operation_id={$operation->id}&status=pending")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', Attendance::STATUS_PENDING)
            ->assertJsonPath('counts', [
                'confirmed' => 1,
                'pending' => 1,
                'total' => 4,
            ])
            ->assertJsonPath('meta.total', 1);
    }

    public function test_attendance_list_is_paginated_ten_per_page_newest_first(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        $operation = $this->createOperation();
        $attendanceIds = [];

        for ($index = 0; $index < 12; $index++) {
            $attendanceIds[] = $this->createAttendance(
                $operation,
                User::factory()->create(),
                Attendance::STATUS_PENDING,
            )->id;
        }

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta', [
                'page' => 2,
                'per_page' => 10,
                'total' => 12,
                'last_page' => 2,
            ])
            ->assertJsonPath('data.0.id', $attendanceIds[1])
            ->assertJsonPath('data.1.id', $attendanceIds[0]);
    }

    public function test_superadmin_can_list_attendance(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->actingAs($superadmin)
            ->getJson('/api/admin/attendance')
            ->assertOk()
            ->assertJsonPath('message', 'OK');
    }

    public function test_attendance_list_requires_authentication(): void
    {
        $this->getJson('/api/admin/attendance')->assertUnauthorized();
    }

    public function test_attendance_list_forbids_volunteers_disabled_admins_and_admins_without_permission(): void
    {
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
        $disabledAdmin = $this->createAdminWithAttendancePermission(['is_active' => false]);

        foreach ([$volunteer, $adminWithoutPermission, $disabledAdmin] as $user) {
            $this->actingAs($user)
                ->getJson('/api/admin/attendance')
                ->assertForbidden();
        }
    }

    public function test_attendance_list_validates_operation_status_and_page_filters(): void
    {
        $admin = $this->createAdminWithAttendancePermission();

        $this->actingAs($admin)
            ->getJson('/api/admin/attendance?operation_id=99999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation_id']);

        $this->getJson('/api/admin/attendance?status=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->getJson('/api/admin/attendance?page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(string $title = 'Santolan Operation'): Operation
    {
        $startsAt = Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc();

        return Operation::create([
            'title' => $title,
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(8),
            'volunteer_slots' => 20,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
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

    private function createVolunteerWithProfile(): User
    {
        $volunteer = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $volunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
        ]);

        return $volunteer;
    }

    private function createAttendance(
        Operation $operation,
        User $volunteer,
        string $status,
        ?string $checkinAt = null,
        ?string $checkoutAt = null,
        ?User $confirmedBy = null,
    ): Attendance {
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => 'signed_up',
            'created_at' => now(),
        ]);

        return Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => $checkinAt
                ? Carbon::parse($checkinAt, 'Asia/Manila')->utc()
                : null,
            'checkout_at' => $checkoutAt
                ? Carbon::parse($checkoutAt, 'Asia/Manila')->utc()
                : null,
            'status' => $status,
            'source' => Attendance::SOURCE_APP,
            'confirmed_by' => $confirmedBy?->id,
            'confirmed_at' => $confirmedBy ? now() : null,
        ]);
    }
}
