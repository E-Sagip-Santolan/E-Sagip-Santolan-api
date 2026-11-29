<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationWriteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00+08:00'));
    }

    public function test_admin_can_create_operation_with_skills_and_activity_log(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $firstAid = $this->createSkill('First Aid');
        $cooking = $this->createSkill('Cooking');

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/operations', $this->validOperationData([
                'skills' => [$firstAid->id, $cooking->id],
            ]))
            ->assertCreated()
            ->assertJsonPath('message', 'Operation created.')
            ->assertJsonPath('data.status', Operation::STATUS_SCHEDULED)
            ->assertJsonPath('data.safety_reminder_version', '1.0')
            ->assertJsonPath('data.skills.0.id', $firstAid->id)
            ->assertJsonPath('data.skills.1.id', $cooking->id);

        $this->assertDatabaseHas('operations', [
            'title' => 'Community Relief Distribution',
            'status' => Operation::STATUS_SCHEDULED,
            'safety_reminder_version' => '1.0',
            'created_by' => $admin->id,
            'starts_at' => '2026-12-10 00:00:00',
            'ends_at' => '2026-12-10 08:00:00',
        ]);
        $operation = Operation::query()->where('title', 'Community Relief Distribution')->firstOrFail();

        $this->assertDatabaseHas('operation_skills', [
            'operation_id' => $operation->id,
            'skill_id' => $firstAid->id,
        ]);
        $this->assertDatabaseHas('operation_skills', [
            'operation_id' => $operation->id,
            'skill_id' => $cooking->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'operation_created',
            'module' => 'operations',
            'ip_address' => '203.0.113.10',
        ]);
    }

    public function test_superadmin_can_create_operation_without_skills(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->actingAs($superadmin)
            ->postJson('/api/operations', $this->validOperationData())
            ->assertCreated()
            ->assertJsonPath('data.skills', []);
    }

    public function test_admin_can_partially_update_operation_replacing_skills_and_reviving_cancelled_operation(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $firstAid = $this->createSkill('First Aid');
        $cooking = $this->createSkill('Cooking');
        $operation = $this->createOperation(Operation::STATUS_CANCELLED);
        $operation->skills()->attach([$firstAid->id, $cooking->id]);

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->putJson("/api/operations/{$operation->id}", [
                'ends_at' => '2026-12-10T17:00:00+08:00',
                'volunteer_slots' => 12,
                'safety_reminder' => 'Wear closed-toe shoes and follow the team lead instructions.',
                'skills' => [$firstAid->id],
                'status' => Operation::STATUS_SCHEDULED,
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Operation updated.')
            ->assertJsonPath('data.status', Operation::STATUS_SCHEDULED)
            ->assertJsonPath('data.volunteer_slots', 12)
            ->assertJsonPath('data.safety_reminder_version', '1.0')
            ->assertJsonCount(1, 'data.skills')
            ->assertJsonPath('data.skills.0.id', $firstAid->id);

        $this->assertDatabaseMissing('operation_skills', [
            'operation_id' => $operation->id,
            'skill_id' => $cooking->id,
        ]);

        $this->putJson("/api/operations/{$operation->id}", [
            'safety_reminder' => 'Wear gloves and closed-toe shoes.',
        ])
            ->assertOk()
            ->assertJsonPath('data.safety_reminder_version', '1.1')
            ->assertJsonPath('data.safety_reminder', 'Wear gloves and closed-toe shoes.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'operation_updated',
            'module' => 'operations',
            'ip_address' => '203.0.113.11',
        ]);
    }

    public function test_write_routes_require_authentication_and_operation_management_permission(): void
    {
        $operation = $this->createOperation();

        $this->postJson('/api/operations', $this->validOperationData())->assertUnauthorized();
        $this->putJson("/api/operations/{$operation->id}", ['title' => 'Updated title'])->assertUnauthorized();

        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $unauthorizedAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledAdmin = $this->createAdminWithOperationPermission(['is_active' => false]);

        foreach ([$volunteer, $unauthorizedAdmin, $disabledAdmin] as $user) {
            $this->actingAs($user)
                ->postJson('/api/operations', $this->validOperationData())
                ->assertForbidden();

            $this->putJson("/api/operations/{$operation->id}", ['title' => 'Updated title'])
                ->assertForbidden();
        }
    }

    public function test_update_returns_404_for_a_missing_operation(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)
            ->putJson('/api/operations/99999', ['title' => 'Updated title'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    public function test_create_and_update_validate_fields_dates_skills_and_slot_limits(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $invalidCreate = $this->validOperationData([
            'ends_at' => '2026-12-10T08:00:00+08:00',
            'volunteer_slots' => 0,
            'skills' => [99999],
        ]);

        $this->actingAs($admin)
            ->postJson('/api/operations', $invalidCreate)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at', 'volunteer_slots', 'skills.0']);

        $operation = $this->createOperation(volunteerSlots: 3);
        $this->createSignup($operation, User::factory()->create());
        $this->createSignup($operation, User::factory()->create());

        $this->putJson("/api/operations/{$operation->id}", [
            'ends_at' => '2026-12-10T07:00:00+08:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at']);

        $this->putJson("/api/operations/{$operation->id}", ['volunteer_slots' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['volunteer_slots']);

        $this->putJson("/api/operations/{$operation->id}", ['skills' => [99999]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['skills.0']);
    }

    public function test_update_cannot_revive_completed_operation(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $operation = $this->createOperation(Operation::STATUS_COMPLETED);

        $this->actingAs($admin)
            ->putJson("/api/operations/{$operation->id}", ['status' => Operation::STATUS_SCHEDULED])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function validOperationData(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Community Relief Distribution',
            'description' => 'Distribute relief packs to residents.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => '2026-12-10T08:00:00+08:00',
            'ends_at' => '2026-12-10T16:00:00+08:00',
            'volunteer_slots' => 10,
            'safety_reminder' => 'Wear closed-toe shoes and follow the team lead instructions.',
        ], $overrides);
    }

    private function createOperation(
        string $status = Operation::STATUS_SCHEDULED,
        int $volunteerSlots = 10,
    ): Operation {
        return Operation::create([
            'title' => 'Test Operation',
            'description' => 'Operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => Carbon::parse('2026-12-10T08:00:00+08:00')->utc(),
            'ends_at' => Carbon::parse('2026-12-10T16:00:00+08:00')->utc(),
            'volunteer_slots' => $volunteerSlots,
            'safety_reminder' => 'Wear closed-toe shoes and follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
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

    private function createSkill(string $name): Skill
    {
        return Skill::create([
            'name' => $name,
            'category' => 'Emergency Response',
        ]);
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
