<?php

namespace Tests\Feature;

use App\Models\AdminAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPersonalAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
    }

    private function createVolunteer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson('/api/admin/me/attendance')->assertStatus(401);
        $this->postJson('/api/admin/me/attendance/checkin')->assertStatus(401);
        $this->postJson('/api/admin/me/attendance/checkout')->assertStatus(401);
    }

    public function test_volunteer_cannot_access_admin_personal_attendance(): void
    {
        $volunteer = $this->createVolunteer();
        Sanctum::actingAs($volunteer);

        $this->getJson('/api/admin/me/attendance')->assertStatus(403);
        $this->postJson('/api/admin/me/attendance/checkin')->assertStatus(403);
        $this->postJson('/api/admin/me/attendance/checkout')->assertStatus(403);
    }

    public function test_admin_can_checkin_checkout_and_view_history(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        // Checkout without active shift -> 422
        $this->postJson('/api/admin/me/attendance/checkout')
            ->assertStatus(422);

        // Check in -> 201
        $checkin = $this->postJson('/api/admin/me/attendance/checkin', [
            'notes' => 'Morning duty',
        ]);
        $checkin->assertStatus(201)
            ->assertJsonPath('data.status', AdminAttendance::STATUS_ACTIVE)
            ->assertJsonPath('data.notes', 'Morning duty');

        // Duplicate check-in while active -> 422
        $this->postJson('/api/admin/me/attendance/checkin')
            ->assertStatus(422);

        // History shows active_shift
        $this->getJson('/api/admin/me/attendance')
            ->assertStatus(200)
            ->assertJsonPath('active_shift.status', AdminAttendance::STATUS_ACTIVE)
            ->assertJsonPath('summary.total_shifts', 1);

        // Check out -> 200
        $checkout = $this->postJson('/api/admin/me/attendance/checkout', [
            'notes' => 'Shift complete',
        ]);
        $checkout->assertStatus(200)
            ->assertJsonPath('data.status', AdminAttendance::STATUS_COMPLETED)
            ->assertJsonPath('data.notes', 'Shift complete');

        // History now has active_shift = null
        $this->getJson('/api/admin/me/attendance')
            ->assertStatus(200)
            ->assertJsonPath('active_shift', null)
            ->assertJsonPath('summary.total_shifts', 1);
    }
}
