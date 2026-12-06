<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VolunteerSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 14:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_volunteer_can_deactivate_own_account_cancelling_future_signups_and_revoking_tokens(): void
    {
        $volunteer = $this->createVolunteer([
            'email' => 'juan@example.com',
            'status' => User::STATUS_APPROVED,
        ]);
        $token = $volunteer->createToken('mobile')->plainTextToken;

        $futureOperation = $this->createOperation('Future Relief', now()->addDay(), now()->addDay()->addHours(4));
        $pastOperation = $this->createOperation('Past Relief', now()->subDays(2), now()->subDays(2)->addHours(4), Operation::STATUS_COMPLETED);

        $futureSignup = Signup::create([
            'operation_id' => $futureOperation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subHour(),
        ]);
        $pastSignup = Signup::create([
            'operation_id' => $pastOperation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(3),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson('/api/me/deactivate', [
                'password' => 'Password123',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $volunteer->id)
            ->assertJsonPath('data.cancelled_future_signups', 1)
            ->assertJsonPath('data.recovery_deadline', now()->copy()->addDays(60)->toIso8601String());

        $fresh = $volunteer->fresh();
        $this->assertFalse($fresh->is_active);
        $this->assertNotNull($fresh->deleted_at);
        $this->assertNotNull($fresh->deletion_requested_at);
        $this->assertCount(0, $fresh->tokens);

        // Future signup is cancelled; historical past signup stays intact.
        $this->assertSame(Signup::STATUS_CANCELLED, $futureSignup->fresh()->status);
        $this->assertSame(Signup::STATUS_SIGNED_UP, $pastSignup->fresh()->status);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'account_deletion_requested',
            'module' => 'volunteers',
            'ip_address' => '203.0.113.50',
        ]);

        // Revoked token returns 401 and login returns 403 explaining the 60-day recovery window.
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertUnauthorized();

        $this->postJson('/api/login', [
            'email' => 'juan@example.com',
            'password' => 'Password123',
        ])->assertForbidden()
            ->assertJsonPath('message', 'This account is scheduled for deletion. Please contact BDRRMC within 60 days to restore it.');
    }

    public function test_admin_can_list_deleted_volunteers_and_restore_within_60_days(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $activeVolunteer = $this->createVolunteer(['name' => 'Active Resident', 'status' => User::STATUS_APPROVED]);
        $deletedVolunteer = $this->createVolunteer([
            'name' => 'Deleted Resident',
            'email' => 'deleted.resident@example.com',
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(30),
            'deletion_requested_at' => now()->subDays(30),
        ]);

        Sanctum::actingAs($admin);

        // Default list and summary exclude soft-deleted volunteers.
        $defaultIds = array_column($this->getJson('/api/volunteers')->assertOk()->json('data'), 'id');
        $this->assertSame([$activeVolunteer->id], $defaultIds);

        $this->getJson('/api/volunteers/summary')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'total' => 1,
                    'pending' => 0,
                    'approved' => 1,
                    'rejected' => 0,
                ],
                'message' => 'OK',
            ]);

        // ?deleted=true lists soft-deleted non-anonymized volunteers.
        $deletedResponse = $this->getJson('/api/volunteers?deleted=true')->assertOk();
        $this->assertSame([$deletedVolunteer->id], array_column($deletedResponse->json('data'), 'id'));
        $this->assertNotNull($deletedResponse->json('data.0.deleted_at'));

        // Restore succeeds within the 60-day window.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.51'])
            ->postJson("/api/volunteers/{$deletedVolunteer->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.id', $deletedVolunteer->id)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.deleted_at', null)
            ->assertJsonPath('data.deletion_requested_at', null)
            ->assertJsonPath('message', 'Volunteer account restored.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'volunteer_restored',
            'module' => 'volunteers',
            'ip_address' => '203.0.113.51',
        ]);

        $this->postJson('/api/login', [
            'email' => 'deleted.resident@example.com',
            'password' => 'Password123',
        ])->assertOk();
    }

    public function test_restore_enforces_409_for_expired_60_day_window_anonymized_and_active_accounts(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $active = $this->createVolunteer(['status' => User::STATUS_APPROVED]);
        $expired = $this->createVolunteer([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(60),
            'deletion_requested_at' => now()->subDays(60),
        ]);
        $anonymized = $this->createVolunteer([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(65),
            'anonymized_at' => now()->subDays(5),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/volunteers/{$active->id}/restore")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Volunteer account is not soft-deleted.');

        $this->postJson("/api/volunteers/{$expired->id}/restore")
            ->assertStatus(409)
            ->assertJsonPath('message', 'The 60-day recovery window has expired for this account.');

        $this->postJson("/api/volunteers/{$anonymized->id}/restore")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Anonymized volunteer accounts cannot be restored.');

        $this->postJson("/api/volunteers/{$admin->id}/restore")->assertNotFound();
        $this->postJson('/api/volunteers/999999/restore')->assertNotFound();
    }

    public function test_pending_soft_deleted_or_archived_volunteers_cannot_be_approved_or_rejected(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $softDeletedPending = $this->createVolunteer([
            'status' => User::STATUS_PENDING,
            'is_active' => false,
            'deleted_at' => now()->subDay(),
            'deletion_requested_at' => now()->subDay(),
        ]);
        $archivedPending = $this->createVolunteer([
            'status' => User::STATUS_PENDING,
            'is_active' => false,
            'archived_at' => now()->subDay(),
            'archive_reason' => 'admin_archived',
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/volunteers/{$softDeletedPending->id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Soft-deleted volunteers cannot be approved.');

        $this->postJson("/api/volunteers/{$softDeletedPending->id}/reject", ['reason' => 'Test'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Soft-deleted volunteers cannot be rejected.');

        $this->postJson("/api/volunteers/{$archivedPending->id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Archived volunteers cannot be approved.');

        $this->postJson("/api/volunteers/{$archivedPending->id}/reject", ['reason' => 'Test'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Archived volunteers cannot be rejected.');

        $this->assertSame(User::STATUS_PENDING, $softDeletedPending->fresh()->status);
        $this->assertSame(User::STATUS_PENDING, $archivedPending->fresh()->status);
    }

    public function test_restore_resyncs_stuck_on_operation_availability_when_operation_has_ended(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $volunteer = $this->createVolunteer([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(5),
            'deletion_requested_at' => now()->subDays(5),
        ]);
        $volunteer->volunteerProfile->forceFill([
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ])->save();

        $endedOp = $this->createOperation('Ended Relief', now()->subDays(6), now()->subDays(4));
        Signup::create([
            'operation_id' => $endedOp->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(7),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/volunteers/{$volunteer->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.availability', VolunteerProfile::AVAILABILITY_AVAILABLE);

        $this->assertSame(
            VolunteerProfile::AVAILABILITY_AVAILABLE,
            $volunteer->fresh()->volunteerProfile->availability,
        );
    }

    public function test_anonymize_personal_data_scrubs_pii_while_preserving_attendance_history(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $volunteer = $this->createVolunteer([
            'name' => 'Maria Realname',
            'email' => 'maria.real@example.com',
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(61),
        ]);
        $volunteer->skills()->attach($skill);

        $operation = $this->createOperation('Flood Relief', now()->subDays(70), now()->subDays(70)->addHours(4), Operation::STATUS_COMPLETED);
        $signup = Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(71),
        ]);
        $attendance = Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => now()->subDays(70),
            'checkout_at' => now()->subDays(70)->addHours(4),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $volunteer->anonymizePersonalData();
        $fresh = $volunteer->fresh();

        $this->assertSame("Deleted Volunteer #{$volunteer->id}", $fresh->name);
        $this->assertSame("deleted_{$volunteer->id}@anon.esagip.local", $fresh->email);
        $this->assertNotNull($fresh->anonymized_at);
        $this->assertNull($fresh->volunteerProfile);
        $this->assertCount(0, $fresh->skills);

        // Historical attendance and signup records remain intact for BDRRMC reports.
        $this->assertDatabaseHas('attendance', [
            'id' => $attendance->id,
            'signup_id' => $signup->id,
            'status' => Attendance::STATUS_CONFIRMED,
        ]);
    }

    public function test_deactivate_and_restore_enforce_401_403_and_422(): void
    {
        $volunteer = $this->createVolunteer(['status' => User::STATUS_APPROVED]);
        $admin = $this->createAdminWithApprovalPermission();

        // 401 unauthenticated
        $this->postJson('/api/me/deactivate', ['password' => 'Password123'])->assertUnauthorized();
        $this->postJson("/api/volunteers/{$volunteer->id}/restore")->assertUnauthorized();

        // 403 admin trying to call volunteer self-deactivate; volunteer trying to call admin restore
        Sanctum::actingAs($admin);
        $this->postJson('/api/me/deactivate', ['password' => 'Password123'])->assertForbidden();

        Sanctum::actingAs($volunteer);
        $this->postJson("/api/volunteers/{$volunteer->id}/restore")->assertForbidden();

        // 422 missing or wrong password on deactivate
        $this->postJson('/api/me/deactivate', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->postJson('/api/me/deactivate', ['password' => 'WrongPassword123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        // 422 invalid or conflicting filters on GET /api/volunteers
        Sanctum::actingAs($admin);
        $this->getJson('/api/volunteers?deleted=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['deleted']);

        $this->getJson('/api/volunteers?archived=true&deleted=true')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['deleted']);
    }

    private function createVolunteer(array $userOverrides = []): User
    {
        $volunteer = User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
            'password' => 'Password123',
        ], $userOverrides));

        $volunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => base64_encode('fake-id-bytes'),
            'id_document_mime' => 'image/jpeg',
            'id_document_size' => 13,
            'id_document_uploaded_at' => now(),
        ]);

        return $volunteer;
    }

    private function createAdminWithApprovalPermission(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'password' => 'Password123',
        ]);
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::VOLUNTEER_APPROVALS,
        ]);

        return $admin;
    }

    private function createOperation(
        string $title,
        Carbon $startsAt,
        Carbon $endsAt,
        string $status = Operation::STATUS_SCHEDULED,
    ): Operation {
        return Operation::create([
            'title' => $title,
            'description' => 'Operation details.',
            'location' => 'Santolan Covered Court',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
            'checkin_code' => Operation::generateCheckinCode(),
        ]);
    }
}
