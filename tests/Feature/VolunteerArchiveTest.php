<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VolunteerArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 12:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_login_updates_last_login_at_for_volunteer_and_admin(): void
    {
        $volunteer = $this->createVolunteer([
            'email' => 'juan@example.com',
            'status' => User::STATUS_APPROVED,
            'last_login_at' => null,
        ]);

        $admin = $this->createAdminWithApprovalPermission([
            'email' => 'approver@example.com',
            'last_login_at' => null,
        ]);

        $this->postJson('/api/login', [
            'email' => 'juan@example.com',
            'password' => 'Password123',
        ])->assertOk();

        $this->assertNotNull($volunteer->fresh()->last_login_at);

        $this->postJson('/api/admin/login', [
            'email' => 'approver@example.com',
            'password' => 'Password123',
        ])->assertOk();

        $this->assertNotNull($admin->fresh()->last_login_at);
    }

    public function test_admin_can_archive_and_reactivate_volunteer_and_filter_archived_list(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $activeVolunteer = $this->createVolunteer([
            'name' => 'Active Volunteer',
            'status' => User::STATUS_APPROVED,
        ]);
        $targetVolunteer = $this->createVolunteer([
            'name' => 'Sleeping Volunteer',
            'email' => 'sleep@example.com',
            'status' => User::STATUS_APPROVED,
        ]);
        $targetToken = $targetVolunteer->createToken('mobile')->plainTextToken;

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.40'])
            ->postJson("/api/volunteers/{$targetVolunteer->id}/archive", [
                'reason' => 'inactivity_12m',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $targetVolunteer->id)
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.archive_reason', 'inactivity_12m')
            ->assertJsonPath('message', 'Volunteer archived.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'volunteer_archived',
            'module' => 'volunteers',
            'ip_address' => '203.0.113.40',
        ]);

        // Archived volunteer's tokens are revoked and cannot log in.
        $this->assertCount(0, $targetVolunteer->fresh()->tokens);
        $this->postJson('/api/login', [
            'email' => 'sleep@example.com',
            'password' => 'Password123',
        ])->assertForbidden()
            ->assertJsonPath('message', 'This account is archived. Please contact BDRRMC to reactivate.');

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$targetToken)
            ->getJson('/api/me')
            ->assertUnauthorized();

        // Default list and summary exclude archived volunteers.
        $defaultIds = array_column(
            $this->actingAs($admin)->getJson('/api/volunteers')->assertOk()->json('data'),
            'id',
        );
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

        // Archived list shows the archived volunteer.
        $archivedIds = array_column(
            $this->getJson('/api/volunteers?archived=true')->assertOk()->json('data'),
            'id',
        );
        $this->assertSame([$targetVolunteer->id], $archivedIds);

        // Reactivate restores access and refreshes last_login_at.
        Carbon::setTestNow(now()->addHour());

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.41'])
            ->postJson("/api/volunteers/{$targetVolunteer->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.id', $targetVolunteer->id)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.archived_at', null)
            ->assertJsonPath('data.archive_reason', null)
            ->assertJsonPath('message', 'Volunteer reactivated.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'volunteer_reactivated',
            'module' => 'volunteers',
            'ip_address' => '203.0.113.41',
        ]);

        $this->postJson('/api/login', [
            'email' => 'sleep@example.com',
            'password' => 'Password123',
        ])->assertOk();
    }

    public function test_archive_and_reactivate_enforce_409_and_404_guards(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $volunteer = $this->createVolunteer(['status' => User::STATUS_APPROVED]);
        $softDeleted = $this->createVolunteer([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($admin);

        // Cannot reactivate a non-archived volunteer.
        $this->postJson("/api/volunteers/{$volunteer->id}/reactivate")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Volunteer is not archived.');

        // Cannot archive twice.
        $this->postJson("/api/volunteers/{$volunteer->id}/archive")->assertOk();
        $this->postJson("/api/volunteers/{$volunteer->id}/archive")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Volunteer is already archived.');

        // Cannot archive or reactivate soft-deleted volunteers.
        $this->postJson("/api/volunteers/{$softDeleted->id}/archive")
            ->assertStatus(409);
        $this->postJson("/api/volunteers/{$softDeleted->id}/reactivate")
            ->assertStatus(409);

        // Cannot target an admin account or missing user.
        $this->postJson("/api/volunteers/{$admin->id}/archive")->assertNotFound();
        $this->postJson('/api/volunteers/999999/reactivate')->assertNotFound();
    }

    public function test_reactivate_resyncs_stuck_on_operation_availability_when_operation_has_ended(): void
    {
        $admin = $this->createAdminWithApprovalPermission();
        $volunteer = $this->createVolunteer([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'archived_at' => now()->subDays(10),
            'archive_reason' => 'admin_archived',
        ]);
        $volunteer->volunteerProfile->forceFill([
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ])->save();

        $endedOperation = Operation::create([
            'title' => 'Ended Relief',
            'description' => 'Operation details.',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->subDays(12),
            'ends_at' => now()->subDays(9),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow coordinator instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
            'checkin_code' => Operation::generateCheckinCode(),
        ]);

        Signup::create([
            'operation_id' => $endedOperation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(13),
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/volunteers/{$volunteer->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.availability', VolunteerProfile::AVAILABILITY_AVAILABLE);

        $this->assertSame(
            VolunteerProfile::AVAILABILITY_AVAILABLE,
            $volunteer->fresh()->volunteerProfile->availability,
        );
    }

    public function test_volunteer_archiving_enforces_401_403_and_422(): void
    {
        $volunteer = $this->createVolunteer(['status' => User::STATUS_APPROVED]);

        // 401 unauthenticated
        $this->postJson("/api/volunteers/{$volunteer->id}/archive")->assertUnauthorized();
        $this->postJson("/api/volunteers/{$volunteer->id}/reactivate")->assertUnauthorized();

        // 403 volunteer and admin without volunteer_approvals
        Sanctum::actingAs($volunteer);
        $this->postJson("/api/volunteers/{$volunteer->id}/archive")->assertForbidden();
        $this->postJson("/api/volunteers/{$volunteer->id}/reactivate")->assertForbidden();

        $opsAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $opsAdmin->adminPermissions()->create(['permission' => AdminPermission::OPERATION_MANAGEMENT]);

        Sanctum::actingAs($opsAdmin);
        $this->postJson("/api/volunteers/{$volunteer->id}/archive")->assertForbidden();
        $this->postJson("/api/volunteers/{$volunteer->id}/reactivate")->assertForbidden();

        // 422 validation errors
        $approver = $this->createAdminWithApprovalPermission();
        Sanctum::actingAs($approver);

        $this->getJson('/api/volunteers?archived=invalid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['archived']);

        $this->postJson("/api/volunteers/{$volunteer->id}/archive", [
            'reason' => str_repeat('a', 101),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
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
        ]);

        return $volunteer;
    }

    private function createAdminWithApprovalPermission(array $overrides = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'password' => 'Password123',
        ], $overrides));

        $admin->adminPermissions()->create([
            'permission' => AdminPermission::VOLUNTEER_APPROVALS,
        ]);

        return $admin;
    }
}
