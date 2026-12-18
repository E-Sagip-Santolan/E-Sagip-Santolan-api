<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_superadmin_can_list_and_post_general_messages(): void
    {
        $superadmin = User::factory()->create([
            'name' => 'Pedro Bangkal',
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'name' => 'Elena Santos',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($superadmin);
        $this->postJson('/api/admin/chats', [
            'message' => '  Verify volunteer valid IDs before Saturday.  ',
        ])->assertCreated()
            ->assertJsonPath('data.channel', 'general')
            ->assertJsonPath('data.sender_name', 'Pedro Bangkal')
            ->assertJsonPath('data.sender_role', 'Superadmin')
            ->assertJsonPath('data.message', 'Verify volunteer valid IDs before Saturday.')
            ->assertJsonPath('message', 'Message sent to admin chat.');

        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/chats', [
            'message' => 'Copy, checking pending IDs now.',
        ])->assertCreated()
            ->assertJsonPath('data.sender_name', 'Elena Santos')
            ->assertJsonPath('data.sender_role', 'Admin');

        $this->getJson('/api/admin/chats')
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.message', 'Verify volunteer valid IDs before Saturday.')
            ->assertJsonPath('data.1.message', 'Copy, checking pending IDs now.');
    }

    public function test_admins_can_list_peers_and_exchange_private_direct_messages(): void
    {
        $adminA = User::factory()->create([
            'name' => 'Admin Alpha',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $adminB = User::factory()->create([
            'name' => 'Admin Beta',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $adminC = User::factory()->create([
            'name' => 'Admin Gamma',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($adminA);
        $this->getJson('/api/admin/chats/peers')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->postJson('/api/admin/chats', [
            'channel' => 'dm',
            'recipient_id' => $adminB->id,
            'message' => 'Private check on Zone 3 volunteers.',
        ])->assertCreated()
            ->assertJsonPath('data.channel', 'dm')
            ->assertJsonPath('data.recipient_id', $adminB->id)
            ->assertJsonPath('data.recipient_name', 'Admin Beta');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $adminB->id,
            'type' => 'admin_dm',
        ]);

        Sanctum::actingAs($adminB);
        $this->getJson("/api/admin/chats?channel=dm&recipient_id={$adminA->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.message', 'Private check on Zone 3 volunteers.');

        // Third admin cannot see the private DM between Alpha and Beta
        Sanctum::actingAs($adminC);
        $this->getJson("/api/admin/chats?channel=dm&recipient_id={$adminA->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_only_authorized_admins_can_post_announcements(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $announcer = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $announcer->adminPermissions()->create(['permission' => AdminPermission::COMMUNITY_PUBLISHING]);

        $regularAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($regularAdmin);
        $this->postJson('/api/admin/chats', [
            'channel' => 'announcement',
            'message' => 'Unauthorized announcement',
        ])->assertForbidden();

        Sanctum::actingAs($superadmin);
        $this->postJson('/api/admin/chats', [
            'channel' => 'announcement',
            'message' => 'Mandatory briefing at 8:00 AM.',
        ])->assertCreated()
            ->assertJsonPath('data.channel', 'announcement');

        Sanctum::actingAs($announcer);
        $this->postJson('/api/admin/chats', [
            'channel' => 'announcement',
            'message' => 'Updated evacuation center checklist.',
        ])->assertCreated()
            ->assertJsonPath('data.channel', 'announcement');

        Sanctum::actingAs($regularAdmin);
        $this->getJson('/api/admin/chats?channel=announcement')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $regularAdmin->id,
            'type' => 'admin_announcement',
        ]);
    }

    public function test_unauthenticated_requests_are_rejected_with_401(): void
    {
        $this->getJson('/api/admin/chats')->assertUnauthorized();
        $this->getJson('/api/admin/chats/peers')->assertUnauthorized();
        $this->postJson('/api/admin/chats', ['message' => 'Hello'])->assertUnauthorized();
    }

    public function test_volunteer_cannot_access_admin_chats(): void
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($volunteer);

        $this->getJson('/api/admin/chats')->assertForbidden();
        $this->getJson('/api/admin/chats/peers')->assertForbidden();
        $this->postJson('/api/admin/chats', ['message' => 'Hello'])->assertForbidden();
    }

    public function test_post_admin_chat_validates_message_and_dm_recipient(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/chats', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message']);

        $this->postJson('/api/admin/chats', ['message' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message']);

        $this->postJson('/api/admin/chats', ['message' => str_repeat('a', 1001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message']);

        $this->postJson('/api/admin/chats', [
            'channel' => 'dm',
            'recipient_id' => $admin->id,
            'message' => 'Self PM',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['recipient_id']);

        $this->postJson('/api/admin/chats', [
            'channel' => 'dm',
            'recipient_id' => $volunteer->id,
            'message' => 'PM to volunteer',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['recipient_id']);
    }
}
