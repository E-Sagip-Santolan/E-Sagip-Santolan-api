<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\CommunityItem;
use App\Models\EmergencyContact;
use App\Models\EvacuationCenter;
use App\Models\PreparednessTip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommunityEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_community_items_lifecycle_and_volunteer_visibility(): void
    {
        $admin = $this->createCommunityAdmin();
        $volunteer = $this->createApprovedVolunteer();

        // 1. Admin creates a draft item -> 201, logged as community_created.
        Sanctum::actingAs($admin);
        $create = $this->postJson('/api/admin/community-items', [
            'type' => CommunityItem::TYPE_ANNOUNCEMENT,
            'title' => 'Community clean-up',
            'body' => 'Join the community clean-up this Saturday.',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', CommunityItem::STATUS_DRAFT)
            ->assertJsonPath('data.published_by', null)
            ->assertJsonPath('data.published_at', null);

        $itemId = $create->json('data.id');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'community_created',
            'module' => 'Community',
        ]);

        // 2. Draft must NOT appear in volunteer GET /api/community.
        Sanctum::actingAs($volunteer);
        $this->getJson('/api/community')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // 3. Admin updates draft item -> 200, logged as content_updated.
        Sanctum::actingAs($admin);
        $this->putJson("/api/admin/community-items/{$itemId}", [
            'title' => 'Barangay clean-up',
        ])->assertStatus(200)
            ->assertJsonPath('data.title', 'Barangay clean-up');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'content_updated',
            'module' => 'Community',
        ]);

        // 4. Admin publishes item -> 200, sets published_by & published_at, logged as community_published.
        $this->postJson("/api/admin/community-items/{$itemId}/publish")
            ->assertStatus(200)
            ->assertJsonPath('data.status', CommunityItem::STATUS_PUBLISHED)
            ->assertJsonPath('data.published_by', $admin->id);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'community_published',
            'module' => 'Community',
        ]);

        // 5. Published item now appears in volunteer GET /api/community.
        Sanctum::actingAs($volunteer);
        $this->getJson('/api/community')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $itemId);

        // 6. Admin archives item -> 200, logged as community_archived, hidden from volunteers, and 409 on edit.
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/community-items/{$itemId}/archive")
            ->assertStatus(200)
            ->assertJsonPath('data.status', CommunityItem::STATUS_ARCHIVED);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'community_archived',
            'module' => 'Community',
        ]);

        $this->putJson("/api/admin/community-items/{$itemId}", ['title' => 'Nope'])
            ->assertStatus(409);

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/community')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_admin_community_items_list_filters_and_paginates_by_10(): void
    {
        $superadmin = $this->createSuperadmin();

        for ($i = 1; $i <= 12; $i++) {
            CommunityItem::create([
                'type' => $i <= 11 ? CommunityItem::TYPE_ANNOUNCEMENT : CommunityItem::TYPE_ADVISORY,
                'title' => "Item {$i}",
                'body' => 'Body text',
                'status' => $i <= 11 ? CommunityItem::STATUS_DRAFT : CommunityItem::STATUS_PUBLISHED,
            ]);
        }

        Sanctum::actingAs($superadmin);

        $this->getJson('/api/admin/community-items?type=announcement&status=draft&page=2')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 11)
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_admin_and_volunteer_evacuation_centers_emergency_contacts_and_tips(): void
    {
        $admin = $this->createCommunityAdmin();
        $volunteer = $this->createApprovedVolunteer();

        Sanctum::actingAs($admin);

        // Evacuation centers CRUD.
        $centerId = $this->postJson('/api/admin/evacuation-centers', [
            'name' => 'Santolan Covered Court',
            'address' => 'Evangelista St., Santolan',
            'notes' => 'Main shelter',
        ])->assertStatus(201)->json('data.id');

        $this->putJson("/api/admin/evacuation-centers/{$centerId}", ['notes' => 'Updated notes'])
            ->assertStatus(200)
            ->assertJsonPath('data.notes', 'Updated notes');

        // Emergency contacts CRUD.
        $contactId = $this->postJson('/api/admin/emergency-contacts', [
            'name' => 'BDRRMC Hotline',
            'phone_number' => '911',
            'category' => 'Emergency',
        ])->assertStatus(201)->json('data.id');

        $this->putJson("/api/admin/emergency-contacts/{$contactId}", ['phone_number' => '(02) 8646-0000'])
            ->assertStatus(200)
            ->assertJsonPath('data.phone_number', '(02) 8646-0000');

        // Preparedness tips CRUD.
        $tipId = $this->postJson('/api/admin/preparedness-tips', [
            'title' => 'Pack a Go-Bag',
            'body' => 'Keep water and flashlight ready.',
            'source' => 'BDRRMC',
        ])->assertStatus(201)->json('data.id');

        $this->putJson("/api/admin/preparedness-tips/{$tipId}", ['title' => 'Pack an Emergency Go-Bag'])
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'Pack an Emergency Go-Bag');

        // Volunteer endpoints return all created collections.
        Sanctum::actingAs($volunteer);
        $this->getJson('/api/evacuation-centers')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson('/api/emergency-contacts')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson('/api/preparedness-tips')->assertStatus(200)->assertJsonCount(1, 'data');

        // Admin deletes all three and logs content_deleted.
        Sanctum::actingAs($admin);
        $this->deleteJson("/api/admin/evacuation-centers/{$centerId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $centerId);
        $this->deleteJson("/api/admin/emergency-contacts/{$contactId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $contactId);
        $this->deleteJson("/api/admin/preparedness-tips/{$tipId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $tipId);

        $this->assertSame(0, EvacuationCenter::count());
        $this->assertSame(0, EmergencyContact::count());
        $this->assertSame(0, PreparednessTip::count());
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'content_deleted',
            'module' => 'Community',
        ]);
    }

    public function test_community_endpoints_enforce_authentication_and_permissions(): void
    {
        $this->getJson('/api/admin/community-items')->assertStatus(401);
        $this->getJson('/api/evacuation-centers')->assertStatus(401);
        $this->getJson('/api/emergency-contacts')->assertStatus(401);
        $this->getJson('/api/preparedness-tips')->assertStatus(401);

        $otherAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $otherAdmin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        Sanctum::actingAs($otherAdmin);
        $this->getJson('/api/admin/community-items')->assertStatus(403);
        $this->postJson('/api/admin/community-items', [])->assertStatus(403);
        $this->getJson('/api/admin/evacuation-centers')->assertStatus(403);
        $this->getJson('/api/admin/emergency-contacts')->assertStatus(403);
        $this->getJson('/api/admin/preparedness-tips')->assertStatus(403);
        $this->getJson('/api/evacuation-centers')->assertStatus(403);

        $volunteer = $this->createApprovedVolunteer();
        Sanctum::actingAs($volunteer);
        $this->getJson('/api/admin/community-items')->assertStatus(403);
        $this->postJson('/api/admin/evacuation-centers', [])->assertStatus(403);

        $superadmin = $this->createSuperadmin();
        Sanctum::actingAs($superadmin);
        $this->postJson('/api/admin/community-items', ['title' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type', 'title', 'body']);
        $this->postJson('/api/admin/evacuation-centers', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'address']);
        $this->postJson('/api/admin/emergency-contacts', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'phone_number']);
        $this->postJson('/api/admin/preparedness-tips', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'body']);
    }

    private function createCommunityAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::COMMUNITY_PUBLISHING]);

        return $admin;
    }

    private function createSuperadmin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
    }

    private function createApprovedVolunteer(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
    }
}
