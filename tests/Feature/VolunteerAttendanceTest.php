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

class VolunteerAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 08:05:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_checkin_checkout_and_history_end_to_end_sequence(): void
    {
        $volunteer = $this->createVolunteer();
        $otherVolunteer = $this->createVolunteer();
        $admin = $this->createAttendanceAdmin();

        $operation = $this->createOperation([
            'starts_at' => Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-10 14:00:00', 'Asia/Manila')->utc(),
            'checkin_code' => '482910',
        ]);

        $signup = Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);

        // Other volunteer's record must not appear in caller's history.
        $otherSignup = Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $otherVolunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDay(),
        ]);
        Attendance::create([
            'signup_id' => $otherSignup->id,
            'checkin_at' => now(),
            'checkout_at' => now()->addHours(2),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        Sanctum::actingAs($volunteer);

        // 1. Wrong code -> 422.
        $this->postJson("/api/operations/{$operation->id}/checkin", ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'That code is not correct.');

        // 2. Right code -> 201 + activity log.
        $checkinResponse = $this->postJson("/api/operations/{$operation->id}/checkin", ['code' => '482910'])
            ->assertStatus(201)
            ->assertJsonPath('data.signup_id', $signup->id)
            ->assertJsonPath('data.operation_id', $operation->id)
            ->assertJsonPath('data.status', Attendance::STATUS_PENDING)
            ->assertJsonPath('data.source', Attendance::SOURCE_APP)
            ->assertJsonPath('data.checkout_at', null)
            ->assertJsonPath('message', 'Checked in successfully.');

        $attendanceId = $checkinResponse->json('data.id');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'attendance_checkin',
            'module' => 'Attendance',
            'ip_address' => '127.0.0.1',
        ]);

        // 3. Duplicate check-in -> 409.
        $this->postJson("/api/operations/{$operation->id}/checkin", ['code' => '482910'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'You already checked in.');

        // 4. Advance server clock 2.5 hours and check out -> 200 + activity log.
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:35:00', 'Asia/Manila'));

        $this->postJson("/api/operations/{$operation->id}/checkout")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $attendanceId)
            ->assertJsonPath('data.status', Attendance::STATUS_PENDING)
            ->assertJsonPath('data.hours', 0)
            ->assertJsonPath('message', 'Checked out successfully.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'attendance_checkout',
            'module' => 'Attendance',
            'ip_address' => '127.0.0.1',
        ]);

        // 5. History while pending shows 0 hours and 0 total_hours, scoped to caller.
        $this->getJson('/api/me/attendance')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.records')
            ->assertJsonPath('data.records.0.id', $attendanceId)
            ->assertJsonPath('data.records.0.status', Attendance::STATUS_PENDING)
            ->assertJsonPath('data.records.0.hours', 0)
            ->assertJsonPath('data.total_hours', 0);

        // 6. Admin confirms attendance -> history shows 2.5 hours and 2.5 total_hours.
        Sanctum::actingAs($admin);
        $this->postJson("/api/attendance/{$attendanceId}/confirm")->assertStatus(200);

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/me/attendance')
            ->assertStatus(200)
            ->assertJsonPath('data.records.0.status', Attendance::STATUS_CONFIRMED)
            ->assertJsonPath('data.records.0.hours', 2.5)
            ->assertJsonPath('data.total_hours', 2.5);
    }

    public function test_checkin_blocks_early_non_scheduled_and_non_signed_up_volunteers(): void
    {
        $volunteer = $this->createVolunteer();
        $unsignedVolunteer = $this->createVolunteer();

        $futureOp = $this->createOperation([
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(5),
        ]);
        $completedOp = $this->createOperation([
            'status' => Operation::STATUS_COMPLETED,
        ]);

        Signup::create([
            'operation_id' => $futureOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        Sanctum::actingAs($volunteer);

        $this->postJson("/api/operations/{$futureOp->id}/checkin", ['code' => '482910'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Check-in has not opened yet.');

        $this->postJson("/api/operations/{$completedOp->id}/checkin", ['code' => '482910'])
            ->assertStatus(409);

        $openOp = $this->createOperation();
        Sanctum::actingAs($unsignedVolunteer);
        $this->postJson("/api/operations/{$openOp->id}/checkin", ['code' => '482910'])
            ->assertStatus(409);
    }

    public function test_checkout_allows_completed_operation_and_blocks_cancelled_or_duplicate(): void
    {
        $volunteer = $this->createVolunteer();

        $completedOp = $this->createOperation(['status' => Operation::STATUS_COMPLETED]);
        $signupCompleted = Signup::create([
            'operation_id' => $completedOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        Attendance::create([
            'signup_id' => $signupCompleted->id,
            'checkin_at' => now()->subHour(),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $cancelledOp = $this->createOperation(['status' => Operation::STATUS_CANCELLED]);
        $signupCancelled = Signup::create([
            'operation_id' => $cancelledOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        Attendance::create([
            'signup_id' => $signupCancelled->id,
            'checkin_at' => now()->subHour(),
            'checkout_at' => null,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        Sanctum::actingAs($volunteer);

        $this->postJson("/api/operations/{$cancelledOp->id}/checkout")
            ->assertStatus(409);

        $this->postJson("/api/operations/{$completedOp->id}/checkout")
            ->assertStatus(200);

        $this->postJson("/api/operations/{$completedOp->id}/checkout")
            ->assertStatus(409);
    }

    public function test_volunteer_attendance_endpoints_require_approved_active_volunteer(): void
    {
        $operation = $this->createOperation();

        $this->postJson("/api/operations/{$operation->id}/checkin", ['code' => '482910'])->assertStatus(401);
        $this->postJson("/api/operations/{$operation->id}/checkout")->assertStatus(401);
        $this->getJson('/api/me/attendance')->assertStatus(401);

        $pending = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        Sanctum::actingAs($pending);
        $this->postJson("/api/operations/{$operation->id}/checkin", ['code' => '482910'])->assertStatus(403);
        $this->postJson("/api/operations/{$operation->id}/checkout")->assertStatus(403);
        $this->getJson('/api/me/attendance')->assertStatus(403);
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
