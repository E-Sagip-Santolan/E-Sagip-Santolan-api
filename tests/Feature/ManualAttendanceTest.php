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

class ManualAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-30 00:00:00', 'Asia/Manila'));
    }

    public function test_admin_creates_manual_attendance_and_logs_ids_and_ip(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$operation, $volunteer] = $this->createOperationAndVolunteer();

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.41'])
            ->postJson("/api/operations/{$operation->id}/attendance/manual", [
                'user_id' => $volunteer->id,
                'checkin_at' => '2026-12-10T00:00:00Z',
                'checkout_at' => '2026-12-10T04:00:00Z',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $operation->id)
            ->assertJsonPath('data.operation_title', 'Santolan Operation')
            ->assertJsonPath('data.user_id', $volunteer->id)
            ->assertJsonPath('data.volunteer_name', 'Juan Dela Cruz')
            ->assertJsonPath('data.checkin_at', '2026-12-10T08:00:00+08:00')
            ->assertJsonPath('data.checkout_at', '2026-12-10T12:00:00+08:00')
            ->assertJsonPath('data.status', Attendance::STATUS_CONFIRMED)
            ->assertJsonPath('data.source', Attendance::SOURCE_MANUAL)
            ->assertJsonPath('data.hours', 4)
            ->assertJsonPath('data.confirmed_by', $admin->id)
            ->assertJsonPath('data.confirmed_at', '2026-11-30T00:00:00+08:00')
            ->assertJsonPath('message', 'Manual attendance recorded.');

        $attendance = Attendance::query()->firstOrFail();
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'attendance_manual',
            'module' => 'Attendance',
            'details' => "attendance_id={$attendance->id}, volunteer_id={$volunteer->id}, operation_id={$operation->id}",
            'ip_address' => '203.0.113.41',
        ]);
    }

    public function test_manual_attendance_restores_volunteer_availability_and_allows_same_day_signup(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$operation, $volunteer] = $this->createOperationAndVolunteer();
        $profile = VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ]);
        $secondStart = Carbon::parse('2026-12-10 13:00:00', 'Asia/Manila')->utc();
        $secondOperation = Operation::create([
            'title' => 'Afternoon Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $secondStart,
            'ends_at' => $secondStart->copy()->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/operations/{$operation->id}/attendance/manual", [
                'user_id' => $volunteer->id,
                'checkin_at' => '2026-12-10T00:00:00Z',
                'checkout_at' => '2026-12-10T02:00:00Z',
            ])
            ->assertCreated();

        $this->assertSame(VolunteerProfile::AVAILABILITY_AVAILABLE, $profile->fresh()->availability);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$secondOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated()
            ->assertJsonPath('data.operation_id', $secondOperation->id);
    }

    public function test_superadmin_can_create_manual_attendance(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        [$operation, $volunteer] = $this->createOperationAndVolunteer();

        $this->actingAs($superadmin)
            ->postJson("/api/operations/{$operation->id}/attendance/manual", [
                'user_id' => $volunteer->id,
                'checkin_at' => '2026-12-10 08:00:00',
                'checkout_at' => '2026-12-10 12:00:00',
            ])
            ->assertCreated();
    }

    public function test_manual_entry_overwrites_absent_and_rejected_attendance(): void
    {
        $admin = $this->createAdminWithAttendancePermission();

        foreach ([Attendance::STATUS_ABSENT, Attendance::STATUS_REJECTED] as $status) {
            [$operation, $volunteer, $signup] = $this->createOperationAndVolunteer();
            $existing = Attendance::create([
                'signup_id' => $signup->id,
                'checkin_at' => Carbon::parse('2026-12-10 09:00:00', 'Asia/Manila')->utc(),
                'checkout_at' => Carbon::parse('2026-12-10 10:00:00', 'Asia/Manila')->utc(),
                'status' => $status,
                'source' => Attendance::SOURCE_APP,
            ]);

            $this->actingAs($admin)
                ->postJson("/api/operations/{$operation->id}/attendance/manual", [
                    'user_id' => $volunteer->id,
                    'checkin_at' => '2026-12-10 08:00:00',
                    'checkout_at' => '2026-12-10 12:00:00',
                ])
                ->assertOk()
                ->assertJsonPath('data.id', $existing->id)
                ->assertJsonPath('data.status', Attendance::STATUS_CONFIRMED)
                ->assertJsonPath('data.source', Attendance::SOURCE_MANUAL)
                ->assertJsonPath('data.confirmed_by', $admin->id);

            $this->assertDatabaseHas('attendance', [
                'id' => $existing->id,
                'signup_id' => $signup->id,
                'status' => Attendance::STATUS_CONFIRMED,
                'source' => Attendance::SOURCE_MANUAL,
                'confirmed_by' => $admin->id,
            ]);
        }
    }

    public function test_manual_attendance_requires_authentication(): void
    {
        $operation = $this->createOperation();

        $this->postJson("/api/operations/{$operation->id}/attendance/manual", [])
            ->assertUnauthorized();
    }

    public function test_manual_attendance_forbids_volunteers_disabled_admins_and_admins_without_permission(): void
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
        $operation = $this->createOperation();

        foreach ([$volunteer, $disabledAdmin, $adminWithoutPermission] as $user) {
            $this->actingAs($user)
                ->postJson("/api/operations/{$operation->id}/attendance/manual", [])
                ->assertForbidden();
        }
    }

    public function test_manual_attendance_returns_not_found_for_missing_operation(): void
    {
        $admin = $this->createAdminWithAttendancePermission();

        $this->actingAs($admin)
            ->postJson('/api/operations/99999/attendance/manual', [
                'user_id' => User::factory()->create()->id,
                'checkin_at' => '2026-12-10 08:00:00',
                'checkout_at' => '2026-12-10 12:00:00',
            ])
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);
    }

    public function test_manual_attendance_conflicts_without_active_signup_or_for_cancelled_operation(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        [$operation, $volunteer] = $this->createOperationAndVolunteer();

        $this->actingAs($admin)
            ->postJson("/api/operations/{$operation->id}/attendance/manual", [
                'user_id' => User::factory()->create()->id,
                'checkin_at' => '2026-12-10 08:00:00',
                'checkout_at' => '2026-12-10 12:00:00',
            ])
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Volunteer is not signed up for this operation.']);

        $operation->update(['status' => Operation::STATUS_CANCELLED]);
        $this->postJson("/api/operations/{$operation->id}/attendance/manual", [
            'user_id' => $volunteer->id,
            'checkin_at' => '2026-12-10 08:00:00',
            'checkout_at' => '2026-12-10 12:00:00',
        ])
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'Manual attendance cannot be recorded for a cancelled operation.',
            ]);
    }

    public function test_manual_attendance_validates_user_and_times(): void
    {
        $admin = $this->createAdminWithAttendancePermission();
        $operation = $this->createOperation();

        $this->actingAs($admin)
            ->postJson("/api/operations/{$operation->id}/attendance/manual", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id', 'checkin_at', 'checkout_at']);

        [$operation, $volunteer] = $this->createOperationAndVolunteer();
        $this->postJson("/api/operations/{$operation->id}/attendance/manual", [
            'user_id' => $volunteer->id,
            'checkin_at' => '2026-12-10 12:00:00',
            'checkout_at' => '2026-12-10 08:00:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['checkout_at']);

        $this->postJson("/api/operations/{$operation->id}/attendance/manual", [
            'user_id' => 99999,
            'checkin_at' => 'not-a-date',
            'checkout_at' => '2026-12-10 12:00:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id', 'checkin_at']);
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

    private function createOperation(string $status = Operation::STATUS_SCHEDULED): Operation
    {
        $startsAt = Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc();

        return Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(8),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
    }

    /**
     * @return array{Operation, User, Signup}
     */
    private function createOperationAndVolunteer(): array
    {
        $operation = $this->createOperation();
        $volunteer = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $signup = $this->createSignup($operation, $volunteer);

        return [$operation, $volunteer, $signup];
    }

    private function createSignup(Operation $operation, User $volunteer): Signup
    {
        return $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
    }
}
