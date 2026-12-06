<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_can_archive_completed_and_cancelled_operations_and_filter_archived_list(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $completed = $this->createOperation('Completed Op', Operation::STATUS_COMPLETED, now()->subHours(5), now()->subHours(2));
        $naturallyEnded = $this->createOperation('Ended Op', Operation::STATUS_SCHEDULED, now()->subHours(4), now()->subHour());
        $cancelled = $this->createOperation('Cancelled Op', Operation::STATUS_CANCELLED, now()->addHour(), now()->addHours(3));
        $scheduled = $this->createOperation('Upcoming Op', Operation::STATUS_SCHEDULED, now()->addHours(2), now()->addHours(5));

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])
            ->postJson("/api/operations/{$completed->id}/archive")
            ->assertOk()
            ->assertJsonPath('data.id', $completed->id)
            ->assertJsonPath('data.archived_by', $admin->id)
            ->assertJsonPath('message', 'Operation archived.');

        Carbon::setTestNow(now()->addMinute());

        $this->postJson("/api/operations/{$cancelled->id}/archive")
            ->assertOk()
            ->assertJsonPath('data.id', $cancelled->id);

        Carbon::setTestNow(now()->addMinute());

        $this->postJson("/api/operations/{$naturallyEnded->id}/archive")
            ->assertOk()
            ->assertJsonPath('data.id', $naturallyEnded->id);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'operation_archived',
            'module' => 'operations',
            'ip_address' => '203.0.113.30',
        ]);

        // Default list excludes archived operations.
        $activeResponse = $this->getJson('/api/operations')->assertOk();
        $this->assertSame([$scheduled->id], array_column($activeResponse->json('data'), 'id'));

        // Archived list returns archived operations newest archived_at first.
        $archivedResponse = $this->getJson('/api/operations?archived=true')->assertOk();
        $this->assertSame(
            [$naturallyEnded->id, $cancelled->id, $completed->id],
            array_column($archivedResponse->json('data'), 'id'),
        );
        $this->assertSame($admin->id, $archivedResponse->json('data.0.archived_by'));

        // Reports still include archived operations.
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $reportIds = array_column(
            $this->actingAs($superadmin)->getJson('/api/admin/reports/operations')->assertOk()->json('data'),
            'id',
        );
        $this->assertEqualsCanonicalizing(
            [$completed->id, $naturallyEnded->id, $cancelled->id, $scheduled->id],
            $reportIds,
        );
    }

    public function test_admin_can_unarchive_an_archived_operation(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $operation = $this->createOperation('Completed Op', Operation::STATUS_COMPLETED, now()->subHours(5), now()->subHours(2));
        $operation->forceFill([
            'archived_at' => now()->subDay(),
            'archived_by' => $superadmin->id,
        ])->save();

        $this->actingAs($superadmin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.31'])
            ->postJson("/api/operations/{$operation->id}/unarchive")
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'id' => $operation->id,
                    'status' => Operation::STATUS_COMPLETED,
                    'display_status' => Operation::STATUS_COMPLETED,
                    'archived_at' => null,
                    'archived_by' => null,
                ],
                'message' => 'Operation unarchived.',
            ]);

        $this->assertNull($operation->fresh()->archived_at);
        $this->assertNull($operation->fresh()->archived_by);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superadmin->id,
            'action' => 'operation_unarchived',
            'module' => 'operations',
            'ip_address' => '203.0.113.31',
        ]);
    }

    public function test_archive_and_unarchive_enforce_409_status_and_state_guards(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $scheduled = $this->createOperation('Scheduled Op', Operation::STATUS_SCHEDULED, now()->addHour(), now()->addHours(3));
        $ongoing = $this->createOperation('Ongoing Op', Operation::STATUS_SCHEDULED, now()->subHour(), now()->addHour());
        $completed = $this->createOperation('Completed Op', Operation::STATUS_COMPLETED, now()->subHours(4), now()->subHour());

        $this->actingAs($admin)
            ->postJson("/api/operations/{$scheduled->id}/archive")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Only completed or cancelled operations can be archived.');

        $this->postJson("/api/operations/{$ongoing->id}/archive")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Only completed or cancelled operations can be archived.');

        $this->postJson("/api/operations/{$completed->id}/unarchive")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Operation is not archived.');

        $this->postJson("/api/operations/{$completed->id}/archive")->assertOk();

        $this->postJson("/api/operations/{$completed->id}/archive")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Operation is already archived.');

        $cancelled = $this->createOperation('Cancelled Archived Op', Operation::STATUS_CANCELLED, now()->addHour(), now()->addHours(3));
        $cancelled->forceFill([
            'archived_at' => now()->subHour(),
            'archived_by' => $admin->id,
        ])->save();

        // Archived operations cannot be edited, revived, cancelled, or completed until unarchived.
        $this->putJson("/api/operations/{$cancelled->id}", [
            'status' => Operation::STATUS_SCHEDULED,
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Archived operations cannot be edited. Unarchive the operation first.');

        $this->putJson("/api/operations/{$completed->id}", [
            'title' => 'Edited Archived Title',
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Archived operations cannot be edited. Unarchive the operation first.');

        $this->postJson("/api/operations/{$cancelled->id}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Archived operations cannot be modified. Unarchive the operation first.');

        $this->postJson("/api/operations/{$completed->id}/complete")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Archived operations cannot be modified. Unarchive the operation first.');

        $this->assertSame(Operation::STATUS_CANCELLED, $cancelled->fresh()->status);
        $this->assertSame('Completed Op', $completed->fresh()->title);
    }

    public function test_archive_endpoints_enforce_401_403_404_and_422(): void
    {
        $completed = $this->createOperation('Completed Op', Operation::STATUS_COMPLETED, now()->subHours(4), now()->subHour());

        // 401 unauthenticated
        $this->postJson("/api/operations/{$completed->id}/archive")->assertUnauthorized();
        $this->postJson("/api/operations/{$completed->id}/unarchive")->assertUnauthorized();

        // 403 volunteer and admin without operation_management
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$completed->id}/archive")
            ->assertForbidden();
        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$completed->id}/unarchive")
            ->assertForbidden();
        $this->actingAs($volunteer)
            ->getJson('/api/operations?archived=true')
            ->assertForbidden();

        $contentAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $contentAdmin->adminPermissions()->create(['permission' => AdminPermission::COMMUNITY_PUBLISHING]);

        $this->actingAs($contentAdmin)
            ->postJson("/api/operations/{$completed->id}/archive")
            ->assertForbidden();

        $admin = $this->createAdminWithOperationPermission();

        // 404 missing operation
        $this->actingAs($admin)
            ->postJson('/api/operations/999999/archive')
            ->assertNotFound();
        $this->postJson('/api/operations/999999/unarchive')
            ->assertNotFound();

        // 422 invalid archived query parameter
        $this->getJson('/api/operations?archived=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['archived']);
    }

    private function createAdminWithOperationPermission(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);

        return $admin;
    }

    private function createOperation(string $title, string $status, Carbon $startsAt, Carbon $endsAt): Operation
    {
        return Operation::create([
            'title' => $title,
            'description' => 'Operation details.',
            'location' => 'Santolan Covered Court',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
            'checkin_code' => Operation::generateCheckinCode(),
        ]);
    }
}
