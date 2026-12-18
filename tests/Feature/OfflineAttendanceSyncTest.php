<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OfflineAttendanceSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 14:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_volunteer_can_sync_offline_checkin_and_checkout_and_admin_can_confirm_accurate_hours(): void
    {
        $volunteer = $this->createVolunteer();
        $admin = $this->createAttendanceAdmin();

        $operation = $this->createOperation([
            'starts_at' => Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 15:00:00', 'Asia/Manila')->utc(),
            'checkin_code' => '482910',
        ]);

        Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);

        $offlineCheckin = '2026-12-10T08:30:00+08:00';
        $offlineCheckout = '2026-12-10T11:30:00+08:00';

        Sanctum::actingAs($volunteer);

        // 1. Offline check-in synced later.
        $checkinResponse = $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => $offlineCheckin,
        ])
            ->assertCreated()
            ->assertJsonPath('data.checkin_at', $offlineCheckin)
            ->assertJsonPath('data.client_recorded_at', $offlineCheckin)
            ->assertJsonPath('data.client_checkout_at', null)
            ->assertJsonPath('data.recorded_offline', true)
            ->assertJsonPath('data.synced_at', '2026-12-10T14:00:00+08:00')
            ->assertJsonPath('message', 'Checked in successfully.');

        $attendanceId = $checkinResponse->json('data.id');

        // 2. Idempotent retry of the same offline check-in returns 200 without 409 error.
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => $offlineCheckin,
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $attendanceId)
            ->assertJsonPath('message', 'Check-in already synced.');

        // 3. Offline check-out synced 5 minutes later.
        Carbon::setTestNow(Carbon::parse('2026-12-10 14:05:00', 'Asia/Manila'));

        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => $offlineCheckout,
        ])
            ->assertOk()
            ->assertJsonPath('data.checkin_at', $offlineCheckin)
            ->assertJsonPath('data.checkout_at', $offlineCheckout)
            ->assertJsonPath('data.client_checkout_at', $offlineCheckout)
            ->assertJsonPath('data.recorded_offline', true)
            ->assertJsonPath('data.synced_at', '2026-12-10T14:05:00+08:00')
            ->assertJsonPath('message', 'Checked out successfully.');

        // 4. Idempotent retry of the same offline check-out returns 200.
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => $offlineCheckout,
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $attendanceId)
            ->assertJsonPath('message', 'Check-out already synced.');

        // 5. GET /api/my-tasks and GET /api/me/attendance expose offline sync metadata.
        $this->getJson('/api/my-tasks')
            ->assertOk()
            ->assertJsonPath('data.0.my_attendance.recorded_offline', true)
            ->assertJsonPath('data.0.my_attendance.client_recorded_at', $offlineCheckin)
            ->assertJsonPath('data.0.my_attendance.client_checkout_at', $offlineCheckout)
            ->assertJsonPath('data.0.my_attendance.synced_at', '2026-12-10T14:05:00+08:00');

        $this->getJson('/api/me/attendance')
            ->assertOk()
            ->assertJsonPath('data.records.0.recorded_offline', true)
            ->assertJsonPath('data.records.0.client_recorded_at', $offlineCheckin)
            ->assertJsonPath('data.records.0.client_checkout_at', $offlineCheckout);

        // 6. Admin sees offline metadata in /api/admin/attendance and confirms 3.0 hours.
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/attendance?operation_id={$operation->id}")
            ->assertOk()
            ->assertJsonPath('data.0.recorded_offline', true)
            ->assertJsonPath('data.0.client_recorded_at', $offlineCheckin)
            ->assertJsonPath('data.0.client_checkout_at', $offlineCheckout);

        $this->postJson("/api/attendance/{$attendanceId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Attendance::STATUS_CONFIRMED)
            ->assertJsonPath('data.hours', 3)
            ->assertJsonPath('data.recorded_offline', true);
    }

    public function test_online_checkin_can_be_followed_by_offline_checkout(): void
    {
        $volunteer = $this->createVolunteer();
        $operation = $this->createOperation([
            'starts_at' => Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 18:00:00', 'Asia/Manila')->utc(),
        ]);

        Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($volunteer);

        // Online check-in leaves recorded_offline false and synced_at null.
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'Asia/Manila'));
        $this->postJson("/api/operations/{$operation->id}/checkin", ['code' => '482910'])
            ->assertCreated()
            ->assertJsonPath('data.recorded_offline', false)
            ->assertJsonPath('data.client_recorded_at', null)
            ->assertJsonPath('data.synced_at', null);

        // Later offline check-out flips recorded_offline to true while preserving null client_recorded_at.
        Carbon::setTestNow(Carbon::parse('2026-12-10 16:00:00', 'Asia/Manila'));
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => '2026-12-10T12:00:00+08:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.recorded_offline', true)
            ->assertJsonPath('data.client_recorded_at', null)
            ->assertJsonPath('data.client_checkout_at', '2026-12-10T12:00:00+08:00')
            ->assertJsonPath('data.synced_at', '2026-12-10T16:00:00+08:00');
    }

    public function test_offline_sync_enforces_401_403_409_and_422_validation_rules(): void
    {
        $volunteer = $this->createVolunteer();
        $admin = $this->createAttendanceAdmin();
        $operation = $this->createOperation([
            'starts_at' => Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 15:00:00', 'Asia/Manila')->utc(),
        ]);

        Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);

        // 401 unauthenticated
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => '2026-12-10T08:15:00+08:00',
        ])->assertUnauthorized();

        // 403 admin calling volunteer sync endpoint
        Sanctum::actingAs($admin);
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => '2026-12-10T08:15:00+08:00',
        ])->assertForbidden();

        Sanctum::actingAs($volunteer);

        // 422 recorded_offline=true without client_recorded_at
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_recorded_at']);

        // 422 client_recorded_at without recorded_offline=true
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'client_recorded_at' => '2026-12-10T08:15:00+08:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_recorded_at']);

        // 422 future clock skew > 5 minutes
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => now()->addMinutes(6)->toIso8601String(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_recorded_at']);

        // 422 offline check-in timestamp older than 30 days
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => now()->subDays(31)->toIso8601String(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_recorded_at']);

        // 422 offline check-in timestamp earlier than operation starts_at
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => '2026-12-10T07:55:00+08:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_recorded_at']);

        // Valid offline check-in succeeds
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => '2026-12-10T09:00:00+08:00',
        ])->assertCreated();

        // 409 conflicting second offline check-in timestamp
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => '2026-12-10T09:15:00+08:00',
        ])->assertStatus(409);

        // 422 offline check-out validation checks
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_checkout_at']);

        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'client_checkout_at' => '2026-12-10T12:00:00+08:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_checkout_at']);

        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => now()->addMinutes(6)->toIso8601String(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_checkout_at']);

        // 422 offline check-out not after check-in time
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => '2026-12-10T08:50:00+08:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_checkout_at']);

        // Valid offline check-out succeeds
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => '2026-12-10T12:00:00+08:00',
        ])->assertOk();

        // 409 conflicting second offline check-out timestamp
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => '2026-12-10T12:30:00+08:00',
        ])->assertStatus(409);
    }

    public function test_fractional_second_offline_retries_archived_ops_and_fast_clock_live_checkout(): void
    {
        $volunteer = $this->createVolunteer();
        $admin = $this->createAttendanceAdmin();

        $operation = $this->createOperation([
            'starts_at' => Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 18:00:00', 'Asia/Manila')->utc(),
        ]);

        Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($volunteer);

        // Dart/Flutter timestamps include microseconds; retry must still be idempotent (200 OK).
        $fractionalCheckin = '2026-12-10T09:00:00.456789+08:00';
        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => $fractionalCheckin,
        ])->assertCreated();

        $this->postJson("/api/operations/{$operation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => $fractionalCheckin,
        ])->assertOk()
            ->assertJsonPath('message', 'Check-in already synced.');

        $fractionalCheckout = '2026-12-10T11:30:00.987654+08:00';
        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => $fractionalCheckout,
        ])->assertOk();

        $this->postJson("/api/operations/{$operation->id}/checkout", [
            'recorded_offline' => true,
            'client_checkout_at' => $fractionalCheckout,
        ])->assertOk()
            ->assertJsonPath('message', 'Check-out already synced.');

        // Live online checkout is blocked (409) when checkin_at used +4m forward clock skew.
        $skewOperation = $this->createOperation([
            'starts_at' => Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 18:00:00', 'Asia/Manila')->utc(),
        ]);
        Signup::create([
            'operation_id' => $skewOperation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);

        $this->postJson("/api/operations/{$skewOperation->id}/checkin", [
            'code' => '482910',
            'recorded_offline' => true,
            'client_recorded_at' => now()->addMinutes(4)->toIso8601String(),
        ])->assertCreated();

        $this->postJson("/api/operations/{$skewOperation->id}/checkout")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Check-out time cannot be earlier than your recorded check-in time.');

        // Archived operations block checkout (409).
        $archivedCompleted = $this->createOperation([
            'status' => Operation::STATUS_COMPLETED,
            'archived_at' => now()->subHour(),
            'archived_by' => $admin->id,
        ]);
        $archivedSignup = Signup::create([
            'operation_id' => $archivedCompleted->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(2),
        ]);
        Attendance::create([
            'signup_id' => $archivedSignup->id,
            'checkin_at' => now()->subDays(2),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $this->postJson("/api/operations/{$archivedCompleted->id}/checkout")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Cannot check out of an archived operation.');
    }

    private function createVolunteer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
    }

    private function createAttendanceAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::ATTENDANCE_CONFIRMATION]);

        return $admin;
    }

    private function createOperation(array $overrides = []): Operation
    {
        return Operation::create(array_merge([
            'title' => 'Community Relief Distribution',
            'description' => 'Relief packing and distribution.',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(4),
            'volunteer_slots' => 10,
            'checkin_code' => '482910',
            'safety_reminder' => 'Follow safety rules.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ], $overrides));
    }
}
