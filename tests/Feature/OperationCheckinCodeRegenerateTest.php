<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationCheckinCodeRegenerateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-30 00:00:00', 'Asia/Manila'));
    }

    public function test_admin_regenerates_checkin_code_and_logs_the_action(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $operation = $this->createOperation();

        $response = $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.51'])
            ->postJson("/api/operations/{$operation->id}/checkin-code/regenerate")
            ->assertOk()
            ->assertJsonPath('data.operation_id', $operation->id)
            ->assertJsonPath('message', 'Check-in code regenerated.');

        $code = $response->json('data.checkin_code');
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertSame($code, $operation->fresh()->checkin_code);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'checkin_code_regenerated',
            'module' => 'Attendance',
            'details' => "operation_id={$operation->id}",
            'ip_address' => '203.0.113.51',
        ]);
    }

    public function test_superadmin_can_regenerate_checkin_code(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $operation = $this->createOperation();

        $this->actingAs($superadmin)
            ->postJson("/api/operations/{$operation->id}/checkin-code/regenerate")
            ->assertOk()
            ->assertJsonPath('data.operation_id', $operation->id);
    }

    public function test_regeneration_requires_authentication(): void
    {
        $operation = $this->createOperation();

        $this->postJson("/api/operations/{$operation->id}/checkin-code/regenerate")
            ->assertUnauthorized();
    }

    public function test_regeneration_forbids_volunteers_disabled_admins_and_admins_without_permission(): void
    {
        $operation = $this->createOperation();
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledAdmin = $this->createAdminWithOperationPermission(['is_active' => false]);
        $adminWithoutPermission = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        foreach ([$volunteer, $disabledAdmin, $adminWithoutPermission] as $user) {
            $this->actingAs($user)
                ->postJson("/api/operations/{$operation->id}/checkin-code/regenerate")
                ->assertForbidden();
        }
    }

    public function test_regeneration_returns_not_found_for_missing_and_nonnumeric_ids(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $operation = $this->createOperation();

        $this->actingAs($superadmin)
            ->postJson('/api/operations/99999/checkin-code/regenerate')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);

        $this->postJson('/api/operations/abc/checkin-code/regenerate')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);

        $this->postJson('/api/attendance/abc/confirm')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);

        $this->deleteJson("/api/operations/{$operation->id}/signups/abc")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.']);
    }

    public function test_regeneration_conflicts_for_completed_and_cancelled_operations(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $completed = $this->createOperation(Operation::STATUS_COMPLETED);
        $cancelled = $this->createOperation(Operation::STATUS_CANCELLED);

        foreach ([$completed, $cancelled] as $operation) {
            $this->actingAs($admin)
                ->postJson("/api/operations/{$operation->id}/checkin-code/regenerate")
                ->assertStatus(409)
                ->assertExactJson([
                    'message' => 'Check-in code can only be regenerated for scheduled operations.',
                ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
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
            'checkin_code' => '123456',
        ]);
    }
}
