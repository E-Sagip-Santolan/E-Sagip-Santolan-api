<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommunityDirectoryMetadataTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_store_and_update_optional_directory_metadata_and_volunteers_receive_it(): void
    {
        $publisher = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $publisher->adminPermissions()->create(['permission' => AdminPermission::COMMUNITY_PUBLISHING]);

        Sanctum::actingAs($publisher);

        $centerRes = $this->postJson('/api/admin/evacuation-centers', [
            'name' => 'Santolan Covered Court',
            'address' => 'Evangelista St., Santolan',
            'status' => EvacuationCenter::STATUS_STANDBY,
            'capacity_summary' => '300 evacuees',
            'phone_number' => '(02) 8645-1098',
            'notes' => 'Near barangay hall',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'standby')
            ->assertJsonPath('data.capacity_summary', '300 evacuees')
            ->assertJsonPath('data.phone_number', '(02) 8645-1098');

        $this->putJson("/api/admin/evacuation-centers/{$centerRes->json('data.id')}", [
            'status' => EvacuationCenter::STATUS_OPEN,
        ])->assertOk()
            ->assertJsonPath('data.status', 'open');

        // Default status when omitted remains open
        $this->postJson('/api/admin/evacuation-centers', [
            'name' => 'Ilaya Hall',
            'address' => 'Ilaya St., Santolan',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.capacity_summary', null);

        $this->postJson('/api/admin/emergency-contacts', [
            'name' => 'Santolan BDRRMC Hotline',
            'phone_number' => '09171234567',
            'category' => 'Rescue',
            'hours' => '24/7',
            'is_primary' => true,
        ])->assertCreated()
            ->assertJsonPath('data.hours', '24/7')
            ->assertJsonPath('data.is_primary', true);

        $this->postJson('/api/admin/preparedness-tips', [
            'title' => 'Flood Go-Bag',
            'body' => 'Pack water and flashlight.',
            'keywords' => 'flood, go-bag',
            'badge' => 'Essential',
            'phase' => PreparednessTip::PHASE_BEFORE,
            'hazard' => 'Flood',
            'checklist' => ['  Bottled water  ', 'Flashlight'],
            'source' => 'BDRRMC Santolan',
        ])->assertCreated()
            ->assertJsonPath('data.badge', 'Essential')
            ->assertJsonPath('data.phase', 'before')
            ->assertJsonPath('data.hazard', 'Flood')
            ->assertJsonPath('data.checklist', ['Bottled water', 'Flashlight']);

        // Volunteer endpoints return the enriched metadata
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($volunteer);

        $this->getJson('/api/evacuation-centers')
            ->assertOk()
            ->assertJsonPath('data.1.status', 'open')
            ->assertJsonPath('data.1.capacity_summary', '300 evacuees');

        $this->getJson('/api/emergency-contacts')
            ->assertOk()
            ->assertJsonPath('data.0.hours', '24/7')
            ->assertJsonPath('data.0.is_primary', true);

        $this->getJson('/api/preparedness-tips')
            ->assertOk()
            ->assertJsonPath('data.0.phase', 'before')
            ->assertJsonPath('data.0.checklist', ['Bottled water', 'Flashlight']);
    }

    public function test_directory_metadata_endpoints_enforce_401_403_and_422_validation(): void
    {
        $this->postJson('/api/admin/evacuation-centers', [
            'name' => 'Site',
            'address' => 'Addr',
        ])->assertUnauthorized();

        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($volunteer);

        $this->postJson('/api/admin/evacuation-centers', [
            'name' => 'Site',
            'address' => 'Addr',
        ])->assertForbidden();

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($superadmin);

        // Invalid evacuation center status -> 422
        $this->postJson('/api/admin/evacuation-centers', [
            'name' => 'Site',
            'address' => 'Addr',
            'status' => 'unknown_status',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        // Invalid is_primary -> 422
        $this->postJson('/api/admin/emergency-contacts', [
            'name' => 'Hotline',
            'phone_number' => '911',
            'is_primary' => 'not-a-bool',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['is_primary']);

        // Invalid phase & checklist shape -> 422
        $this->postJson('/api/admin/preparedness-tips', [
            'title' => 'Tip',
            'body' => 'Body',
            'phase' => 'invalid_phase',
            'checklist' => 'should-be-array',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['phase', 'checklist']);
    }
}
