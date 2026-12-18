<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationCategoryAndZoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00+08:00'));
    }

    public function test_public_can_fetch_santolan_zones(): void
    {
        $this->getJson('/api/zones')
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonFragment([
                'code' => 'tawiran',
                'name' => 'Sitio Tawiran',
            ]);
    }

    public function test_admin_can_create_and_filter_operation_by_hazard_category_and_zone(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $volunteer = $this->createApprovedVolunteer();

        $this->actingAs($admin)
            ->postJson('/api/operations', [
                'title' => 'Sitio Tawiran Drainage Rehab',
                'description' => 'Clear storm-clogged drainage canals.',
                'location' => 'Sitio Tawiran',
                'hazard_type' => Operation::HAZARD_FLOOD,
                'category' => Operation::CATEGORY_POST_FLOOD_DRAINAGE,
                'zone_code' => 'tawiran',
                'starts_at' => '2026-12-11T08:00:00+08:00',
                'ends_at' => '2026-12-11T12:00:00+08:00',
                'volunteer_slots' => 15,
                'safety_reminder' => 'Wear rubber boots and heavy gloves.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.hazard_type', Operation::HAZARD_FLOOD)
            ->assertJsonPath('data.category', Operation::CATEGORY_POST_FLOOD_DRAINAGE)
            ->assertJsonPath('data.zone_code', 'tawiran')
            ->assertJsonPath('data.zone.name', 'Sitio Tawiran');

        $this->actingAs($admin)
            ->postJson('/api/operations', [
                'title' => 'Sto. Tomas Post-Fire Cleanup',
                'location' => 'Sto. Tomas',
                'hazard_type' => Operation::HAZARD_FIRE,
                'category' => Operation::CATEGORY_POST_FIRE_CLEANUP,
                'zone_code' => 'sto_tomas',
                'starts_at' => '2026-12-12T08:00:00+08:00',
                'ends_at' => '2026-12-12T12:00:00+08:00',
                'volunteer_slots' => 10,
                'safety_reminder' => 'Wear dust masks and follow coordinator safety lines.',
            ])
            ->assertCreated();

        $this->actingAs($volunteer)
            ->getJson('/api/operations?hazard_type=flood&category=post_flood_drainage&zone_code=tawiran')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Sitio Tawiran Drainage Rehab');
    }

    public function test_creating_operation_rejects_mismatched_hazard_category_or_invalid_zone(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)
            ->postJson('/api/operations', [
                'title' => 'Mismatched Fire Drainage',
                'location' => 'Sto. Tomas',
                'hazard_type' => Operation::HAZARD_FIRE,
                'category' => Operation::CATEGORY_POST_FLOOD_DRAINAGE,
                'zone_code' => 'unknown_zone',
                'starts_at' => '2026-12-11T08:00:00+08:00',
                'ends_at' => '2026-12-11T12:00:00+08:00',
                'volunteer_slots' => 10,
                'safety_reminder' => 'Safety first.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category', 'zone_code']);
    }

    public function test_unauthenticated_and_volunteer_cannot_create_operation_with_category(): void
    {
        $volunteer = $this->createApprovedVolunteer();

        $payload = [
            'title' => 'Unauthorized Op',
            'location' => 'Ilaya',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_POST_FLOOD_DEBRIS,
            'zone_code' => 'ilaya',
            'starts_at' => '2026-12-11T08:00:00+08:00',
            'ends_at' => '2026-12-11T12:00:00+08:00',
            'volunteer_slots' => 10,
            'safety_reminder' => 'Safety first.',
        ];

        $this->postJson('/api/operations', $payload)->assertUnauthorized();
        $this->actingAs($volunteer)->postJson('/api/operations', $payload)->assertForbidden();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createAdminWithOperationPermission(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'must_change_password' => false,
        ]);

        AdminPermission::create([
            'user_id' => $admin->id,
            'permission' => 'operation_management',
        ]);

        return $admin;
    }

    private function createApprovedVolunteer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }
}
