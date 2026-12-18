<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperationCommunicationTest extends TestCase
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

    public function test_scoped_updates_chat_polling_notifications_and_auto_lock_when_operation_ends(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $participant = $this->createApprovedVolunteer('Juan Dela Cruz');
        $outsider = $this->createApprovedVolunteer('Outsider Volunteer');

        $operation = Operation::create([
            'title' => 'Tawiran Flood Rehab',
            'description' => 'Clear drainage.',
            'location' => 'Sitio Tawiran',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_POST_FLOOD_DEBRIS,
            'zone_code' => 'tawiran',
            'starts_at' => Carbon::parse('2026-12-11 11:00:00', 'Asia/Manila')->utc(),
            'ends_at' => Carbon::parse('2026-12-11 16:00:00', 'Asia/Manila')->utc(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Wear boots.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);

        Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $participant->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        // Outsider volunteer cannot view or post in operation chat.
        Sanctum::actingAs($outsider);
        $this->getJson("/api/operations/{$operation->id}/updates")->assertForbidden();
        $this->getJson("/api/operations/{$operation->id}/messages")->assertForbidden();
        $this->postJson("/api/operations/{$operation->id}/messages", ['body' => 'Hello'])->assertForbidden();

        // Coordinator posts a pinned update -> participant gets in-app notification.
        Sanctum::actingAs($admin);
        $this->postJson("/api/operations/{$operation->id}/updates", [
            'title' => 'Assembly Point',
            'body' => 'Meet at Tawiran Basketball Court by 10:45 AM.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.author_role_badge', 'Coordinator')
            ->assertJsonPath('data.is_pinned', true);

        // Participant reads notification and checks updates + sends chat message.
        Sanctum::actingAs($participant);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.type', UserNotification::TYPE_OPERATION_UPDATE);

        $this->getJson("/api/operations/{$operation->id}/updates")
            ->assertOk()
            ->assertJsonPath('meta.is_locked', false)
            ->assertJsonCount(1, 'data');

        $firstMsg = $this->postJson("/api/operations/{$operation->id}/messages", [
            'body' => 'On my way to Tawiran court!',
        ])
            ->assertCreated()
            ->assertJsonPath('data.sender_name', 'Juan Dela Cruz')
            ->assertJsonPath('data.sender_role_badge', 'Volunteer')
            ->assertJsonMissingPath('data.sender_email');

        $firstId = $firstMsg->json('data.id');

        // Coordinator replies; polling with after_id returns only the new message.
        Sanctum::actingAs($admin);
        $this->postJson("/api/operations/{$operation->id}/messages", [
            'body' => 'Copy that, see you there!',
        ])
            ->assertCreated()
            ->assertJsonPath('data.sender_role_badge', 'Coordinator');

        Sanctum::actingAs($participant);
        $this->getJson("/api/operations/{$operation->id}/messages?after_id={$firstId}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Copy that, see you there!');

        // Completing the operation locks chat read-only (409 on POST).
        $operation->update(['status' => Operation::STATUS_COMPLETED]);

        $this->getJson("/api/operations/{$operation->id}/messages")
            ->assertOk()
            ->assertJsonPath('meta.is_locked', true);

        $this->postJson("/api/operations/{$operation->id}/messages", [
            'body' => 'Late message',
        ])->assertStatus(409);
    }

    public function test_admin_can_broadcast_targeted_pre_alert_notifications(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $firstAid = Skill::create(['name' => 'Basic First Aid / CPR', 'category' => 'Medical']);

        $matching = $this->createApprovedVolunteer('Matching Volunteer');
        $matching->skills()->attach($firstAid->id);
        VolunteerProfile::create([
            'user_id' => $matching->id,
            'contact_number' => '09171234567',
            'address_area' => 'Sitio Tawiran',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
        ]);

        $unavailable = $this->createApprovedVolunteer('Busy Volunteer');
        $unavailable->skills()->attach($firstAid->id);
        VolunteerProfile::create([
            'user_id' => $unavailable->id,
            'contact_number' => '09179999999',
            'address_area' => 'Sitio Tawiran',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_UNAVAILABLE,
        ]);

        $this->postJson('/api/admin/notifications/broadcast', [])->assertUnauthorized();

        Sanctum::actingAs($matching);
        $this->postJson('/api/admin/notifications/broadcast', [])->assertForbidden();

        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/notifications/broadcast', [
            'title' => '',
            'zone_code' => 'unknown_zone',
        ])->assertUnprocessable()->assertJsonValidationErrors(['title', 'body', 'zone_code']);

        $this->postJson('/api/admin/notifications/broadcast', [
            'title' => 'Standby Pre-Alert: Heavy Rain',
            'body' => 'Please keep your Go-Bag ready for possible Tawiran drainage clearing.',
            'skill_id' => $firstAid->id,
            'zone_code' => 'tawiran',
            'only_available' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.recipients_count', 1);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $matching->id,
            'type' => UserNotification::TYPE_READINESS_PRE_ALERT,
            'title' => 'Standby Pre-Alert: Heavy Rain',
        ]);
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $unavailable->id,
            'type' => UserNotification::TYPE_READINESS_PRE_ALERT,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'notification_broadcast',
            'module' => 'notifications',
        ]);
    }

    private function createApprovedVolunteer(string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
    }

    private function createAdminWithOperationPermission(): User
    {
        $admin = User::factory()->create([
            'name' => 'Coordinator Santos',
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
