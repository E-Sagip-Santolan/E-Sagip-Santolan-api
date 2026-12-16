<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_superadmin_can_list_and_post_admin_chat_messages(): void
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

    public function test_unauthenticated_requests_are_rejected_with_401(): void
    {
        $this->getJson('/api/admin/chats')->assertUnauthorized();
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
        $this->postJson('/api/admin/chats', ['message' => 'Hello'])->assertForbidden();
    }

    public function test_post_admin_chat_validates_message(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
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
    }
}
