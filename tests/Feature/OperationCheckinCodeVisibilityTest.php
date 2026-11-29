<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationCheckinCodeVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00+08:00'));
    }

    public function test_operation_creation_generates_and_returns_a_six_digit_code(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        $response = $this->actingAs($admin)
            ->postJson('/api/operations', [
                'title' => 'Community Relief Distribution',
                'description' => 'Distribute relief packs to residents.',
                'location' => 'Santolan Multi-Purpose Hall',
                'starts_at' => '2026-12-10T08:00:00+08:00',
                'ends_at' => '2026-12-10T16:00:00+08:00',
                'volunteer_slots' => 10,
                'safety_reminder' => 'Wear closed-toe shoes and follow the team lead instructions.',
            ])
            ->assertCreated()
            ->assertJsonPath('message', 'Operation created.');
        $checkinCode = $response->json('data.checkin_code');

        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $checkinCode);
        $this->assertDatabaseHas('operations', [
            'id' => $response->json('data.id'),
            'checkin_code' => $checkinCode,
        ]);
    }

    public function test_admins_receive_checkin_code_on_list_and_detail_but_volunteers_never_do(): void
    {
        $operation = $this->createOperation();
        $admin = $this->createAdminWithOperationPermission();
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/operations')
            ->assertOk()
            ->assertJsonPath('data.0.checkin_code', $operation->checkin_code);

        $this->actingAs($superadmin)
            ->getJson("/api/operations/{$operation->id}")
            ->assertOk()
            ->assertJsonPath('data.checkin_code', $operation->checkin_code);

        $this->actingAs($volunteer)
            ->getJson('/api/operations')
            ->assertOk()
            ->assertJsonMissingPath('data.0.checkin_code');

        $this->getJson("/api/operations/{$operation->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.checkin_code');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(): Operation
    {
        $startsAt = now()->copy()->addHours(2);

        return Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
            'checkin_code' => '004205',
        ]);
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
}
