<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\EvacuationCenter;
use App\Models\FieldReport;
use App\Models\Operation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FieldReportAndMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function fakePng(string $name): UploadedFile
    {
        $rawPng = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );

        return UploadedFile::fake()->createWithContent($name, (string) $rawPng);
    }

    public function test_volunteer_submits_report_with_encrypted_photo_toggles_upvote_and_views_map(): void
    {
        $volunteer = $this->createApprovedVolunteer();
        $otherVolunteer = $this->createApprovedVolunteer();

        EvacuationCenter::create([
            'name' => 'Santolan Elementary School',
            'address' => 'Evangeline St., Santolan',
            'status' => 'open',
            'capacity_summary' => '950 families',
            'phone_number' => '0286430000',
        ]);

        Sanctum::actingAs($volunteer);

        $created = $this->post('/api/field-reports', [
            'title' => 'Clogged Storm Drain Along Paseo',
            'description' => 'Lingering silt blocking drainage after floodwaters receded.',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'zone_code' => 'paseo_de_animales',
            'location_detail' => 'Near corner alley',
            'photo' => $this->fakePng('drain.png'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', FieldReport::STATUS_PENDING_REVIEW)
            ->assertJsonPath('data.has_photo', true)
            ->assertJsonPath('data.zone.name', 'Paseo de Animales')
            ->assertJsonMissingPath('data.photo_data');

        $reportId = $created->json('data.id');

        $this->get("/api/field-reports/{$reportId}/photo")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        Sanctum::actingAs($otherVolunteer);

        $this->postJson("/api/field-reports/{$reportId}/upvote")
            ->assertOk()
            ->assertJsonPath('data.upvotes_count', 1)
            ->assertJsonPath('data.has_upvoted', true);

        $this->getJson('/api/field-reports')
            ->assertOk()
            ->assertJsonPath('data.0.id', $reportId)
            ->assertJsonPath('data.0.has_upvoted', true);

        // Toggle removes upvote.
        $this->postJson("/api/field-reports/{$reportId}/upvote")
            ->assertOk()
            ->assertJsonPath('data.upvotes_count', 0)
            ->assertJsonPath('data.has_upvoted', false);

        // Community map returns static zone pins + evacuation centers.
        $map = $this->getJson('/api/community/map')
            ->assertOk()
            ->assertJsonCount(1, 'data.evacuation_centers');

        $paseoPin = collect($map->json('data.zones'))->firstWhere('zone_code', 'paseo_de_animales');
        $this->assertNotNull($paseoPin);
        $this->assertSame('amber', $paseoPin['pin_color']);
        $this->assertSame(1, $paseoPin['urgent_reports_count']);
    }

    public function test_admin_can_convert_report_to_operation_and_triage_others(): void
    {
        $volunteer = $this->createApprovedVolunteer();
        $admin = $this->createAdminWithOperationPermission();

        $report = FieldReport::create([
            'user_id' => $volunteer->id,
            'title' => 'Post-Fire Debris Clearing',
            'description' => 'Cleared perimeter ash and minor debris.',
            'hazard_type' => Operation::HAZARD_FIRE,
            'zone_code' => 'm_de_leon',
            'status' => FieldReport::STATUS_PENDING_REVIEW,
            'upvotes_count' => 4,
        ]);

        $secondReport = FieldReport::create([
            'user_id' => $volunteer->id,
            'title' => 'Downed Electric Pole',
            'description' => 'Requires Meralco / LGU engineering.',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'zone_code' => 'ilaya',
            'status' => FieldReport::STATUS_PENDING_REVIEW,
            'upvotes_count' => 1,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/field-reports')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->postJson("/api/admin/field-reports/{$report->id}/convert", [
            'starts_at' => '2026-12-12T08:00:00+08:00',
            'ends_at' => '2026-12-12T12:00:00+08:00',
            'volunteer_slots' => 12,
            'safety_reminder' => 'Wear dust masks and heavy gloves.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.report.status', FieldReport::STATUS_CONVERTED_TO_OPERATION)
            ->assertJsonPath('data.operation.hazard_type', Operation::HAZARD_FIRE)
            ->assertJsonPath('data.operation.zone_code', 'm_de_leon')
            ->assertJsonPath('data.operation.category', Operation::CATEGORY_POST_FIRE_CLEANUP);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'field_report_converted',
            'module' => 'operations',
        ]);

        // Converting again returns 409 Conflict.
        $this->postJson("/api/admin/field-reports/{$report->id}/convert", [
            'starts_at' => '2026-12-12T08:00:00+08:00',
            'ends_at' => '2026-12-12T12:00:00+08:00',
            'volunteer_slots' => 12,
            'safety_reminder' => 'Wear dust masks.',
        ])->assertStatus(409);

        // Triage second report as referred_lgu.
        $this->postJson("/api/admin/field-reports/{$secondReport->id}/triage", [
            'status' => FieldReport::STATUS_REFERRED_LGU,
            'admin_note' => 'Referred to Pasig Engineering & Meralco.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', FieldReport::STATUS_REFERRED_LGU);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'field_report_triaged',
            'module' => 'operations',
        ]);

        // Closed report cannot be upvoted.
        Sanctum::actingAs($volunteer);
        $this->postJson("/api/field-reports/{$secondReport->id}/upvote")->assertStatus(409);
    }

    public function test_field_reports_enforce_auth_permissions_and_validation(): void
    {
        $this->getJson('/api/field-reports')->assertUnauthorized();
        $this->getJson('/api/community/map')->assertUnauthorized();
        $this->postJson('/api/field-reports', [])->assertUnauthorized();

        $pendingVolunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);
        $volunteer = $this->createApprovedVolunteer();

        Sanctum::actingAs($pendingVolunteer);
        $this->getJson('/api/field-reports')->assertForbidden();
        $this->getJson('/api/community/map')->assertForbidden();

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/admin/field-reports')->assertForbidden();
        $this->postJson('/api/field-reports', [
            'title' => 'Invalid Hazard',
            'description' => 'Test',
            'hazard_type' => 'earthquake',
            'zone_code' => 'unknown_zone',
        ])->assertUnprocessable()->assertJsonValidationErrors(['hazard_type', 'zone_code']);
    }

    private function createApprovedVolunteer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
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
