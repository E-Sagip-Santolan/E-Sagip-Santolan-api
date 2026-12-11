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

class OperationSkillInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_creating_operation_with_skills_auto_invites_top_matches_and_volunteers_can_accept_or_decline(): void
    {
        $admin = $this->createOperationAdmin();
        $firstAid = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $logistics = Skill::create(['name' => 'Logistics', 'category' => 'Relief']);

        $v1 = $this->createVolunteer('Juan FirstAid', 'Ilaya / Barangay Proper', 'available', [$firstAid->id, $logistics->id]);
        $v2 = $this->createVolunteer('Maria Logistics', 'Concepcion', 'available', [$logistics->id]);
        $v3 = $this->createVolunteer('Pedro Backup', 'Sitio Tawiran', 'available', [$firstAid->id]);
        $unskilled = $this->createVolunteer('No Matching Skill', 'Ilaya', 'available', []);

        Sanctum::actingAs($admin);

        // 1. Admin creates a 2-slot operation requiring First Aid & Logistics -> top 2 matches auto-invited!
        $create = $this->postJson('/api/operations', [
            'title' => 'Ilaya Medical & Relief Dispatch',
            'description' => 'Urgent post-flood medical and relief station.',
            'location' => 'Ilaya / Barangay Proper',
            'hazard_type' => Operation::HAZARD_FLOOD,
            'category' => Operation::CATEGORY_RELIEF_DISTRIBUTION,
            'zone_code' => 'ilaya',
            'starts_at' => Carbon::parse('2026-12-13 08:00:00', 'Asia/Manila')->toIso8601String(),
            'ends_at' => Carbon::parse('2026-12-13 13:00:00', 'Asia/Manila')->toIso8601String(),
            'volunteer_slots' => 2,
            'safety_reminder' => 'Wear PPE and check in with coordinator.',
            'skills' => [$firstAid->id, $logistics->id],
        ])->assertCreated()
            ->assertJsonPath('meta.auto_invited_count', 2)
            ->assertJsonPath('data.signed_up_count', 0);

        $opId = (int) $create->json('data.id');
        $invitedIds = $create->json('meta.auto_invited_user_ids');

        $this->assertSame([$v1->id, $v2->id], $invitedIds);
        $this->assertDatabaseMissing('signups', ['operation_id' => $opId, 'user_id' => $unskilled->id]);

        // Both invited volunteers received in-app notifications.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $v1->id,
            'type' => UserNotification::TYPE_OPERATION_INVITATION,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $v2->id,
            'type' => UserNotification::TYPE_OPERATION_INVITATION,
        ]);

        // Recommended volunteers endpoint reflects invitation_status = invited on v1 & v2, null on v3.
        $recList = $this->getJson("/api/operations/{$opId}/recommended-volunteers")
            ->assertOk()
            ->assertJsonPath('data.0.user_id', $v1->id)
            ->assertJsonPath('data.0.invitation_status', Signup::STATUS_INVITED)
            ->assertJsonPath('data.1.user_id', $v2->id)
            ->assertJsonPath('data.1.invitation_status', Signup::STATUS_INVITED);

        $v3Row = collect($recList->json('data'))->firstWhere('user_id', $v3->id);
        $this->assertNull($v3Row['invitation_status']);

        // 2. Volunteer 1 views pending invitation, fails without safety_acknowledged, then accepts!
        Sanctum::actingAs($v1);

        $this->getJson('/api/my-invitations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $opId)
            ->assertJsonPath('data.0.invitation_status', Signup::STATUS_INVITED)
            ->assertJsonPath('data.0.safety_reminder', 'Wear PPE and check in with coordinator.');

        $this->postJson("/api/operations/{$opId}/accept-invitation", [
            'safety_acknowledged' => false,
        ])->assertUnprocessable();

        $this->postJson("/api/operations/{$opId}/accept-invitation", [
            'safety_acknowledged' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', Signup::STATUS_SIGNED_UP)
            ->assertJsonPath('message', 'Operation assignment accepted.');

        $this->getJson('/api/my-invitations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/my-tasks')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $opId);

        // 3. Volunteer 2 declines the invitation -> status becomes declined & removed from recommended feed.
        Sanctum::actingAs($v2);

        $this->postJson("/api/operations/{$opId}/decline-invitation")
            ->assertOk()
            ->assertJsonPath('data.status', Signup::STATUS_DECLINED);

        $this->getJson('/api/my-invitations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/operations/recommended')->assertOk()->assertJsonCount(0, 'data');

        // 4. Admin sees v2 declined and manually invites v3 to fill the remaining open slot!
        Sanctum::actingAs($admin);

        $afterDecline = $this->getJson("/api/operations/{$opId}/recommended-volunteers")->assertOk();
        $v2Row = collect($afterDecline->json('data'))->firstWhere('user_id', $v2->id);
        $this->assertSame(Signup::STATUS_DECLINED, $v2Row['invitation_status']);

        $this->postJson("/api/operations/{$opId}/invite", [
            'user_ids' => [$v3->id],
        ])->assertOk()
            ->assertJsonPath('data.invited_count', 1)
            ->assertJsonPath('data.invited_user_ids.0', $v3->id);

        // 5. Volunteer 3 accepts!
        Sanctum::actingAs($v3);
        $this->postJson("/api/operations/{$opId}/accept-invitation", [
            'safety_acknowledged' => true,
            'reminder_version' => '1.0',
        ])->assertOk()
            ->assertJsonPath('data.status', Signup::STATUS_SIGNED_UP);

        $this->assertSame(2, Operation::findOrFail($opId)->activeSignups()->count());
    }

    public function test_auto_invite_can_be_disabled_and_guards_permissions_and_full_operations(): void
    {
        $admin = $this->createOperationAdmin();
        $firstAid = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $v1 = $this->createVolunteer('Vol 1', 'Ilaya', 'available', [$firstAid->id]);
        $v2 = $this->createVolunteer('Vol 2', 'Ilaya', 'available', [$firstAid->id]);

        Sanctum::actingAs($admin);

        // Passing auto_invite = false skips auto-assignment on creation.
        $created = $this->postJson('/api/operations', [
            'title' => 'Manual Invite Only Op',
            'location' => 'Ilaya',
            'zone_code' => 'ilaya',
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'ends_at' => now()->addDays(2)->addHours(3)->toIso8601String(),
            'volunteer_slots' => 1,
            'safety_reminder' => 'Follow rules.',
            'skills' => [$firstAid->id],
            'auto_invite' => false,
        ])->assertCreated()
            ->assertJsonPath('meta.auto_invited_count', 0);

        $opId = (int) $created->json('data.id');

        // Invite both v1 and v2 to a 1-slot operation; once v1 accepts, v2 gets 422 full error.
        $this->postJson("/api/operations/{$opId}/invite", [
            'user_ids' => [$v1->id, $v2->id],
        ])->assertOk()->assertJsonPath('data.invited_count', 2);

        Sanctum::actingAs($v1);
        $this->postJson("/api/operations/{$opId}/accept-invitation", ['safety_acknowledged' => true])->assertOk();

        Sanctum::actingAs($v2);
        $this->postJson("/api/operations/{$opId}/accept-invitation", ['safety_acknowledged' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);

        // Auth & RBAC guards.
        $this->postJson("/api/operations/{$opId}/invite", ['user_ids' => [$v2->id]])->assertForbidden();

        $unprivilegedAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($unprivilegedAdmin);
        $this->postJson("/api/operations/{$opId}/invite", ['user_ids' => [$v2->id]])->assertForbidden();
        $this->getJson('/api/my-invitations')->assertForbidden();
    }

    private function createOperationAdmin(): User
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

    /**
     * @param  array<int, int>  $skillIds
     */
    private function createVolunteer(
        string $name,
        string $addressArea,
        string $availability,
        array $skillIds,
    ): User {
        $user = User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        VolunteerProfile::create([
            'user_id' => $user->id,
            'contact_number' => '09171234567',
            'address_area' => $addressArea,
            'birthdate' => '1999-03-10',
            'is_resident' => true,
            'availability' => $availability,
        ]);

        if ($skillIds !== []) {
            $user->skills()->sync($skillIds);
        }

        return $user;
    }
}
