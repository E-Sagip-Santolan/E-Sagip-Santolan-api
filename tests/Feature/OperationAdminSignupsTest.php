<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Skill;
use App\Models\Signup;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationAdminSignupsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila'));
    }

    public function test_admin_lists_active_signups_with_contact_acknowledgment_and_pagination(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $operation = $this->createOperation();
        $firstVolunteer = $this->createVolunteerWithProfile('Juan Dela Cruz', 'juan@example.com');
        $secondVolunteer = $this->createVolunteerWithProfile('Maria Santos', 'maria@example.com');
        $skill = Skill::create([
            'name' => 'First Aid',
            'category' => 'Medical',
        ]);
        $secondVolunteer->skills()->attach($skill->id);
        $firstSignup = $this->createSignup($operation, $firstVolunteer);
        $this->createAcknowledgment($firstSignup, '1.0', '2026-11-29 09:10:00');
        $secondSignup = $this->createSignup($operation, $secondVolunteer);
        $this->createAcknowledgment($secondSignup, '1.1', '2026-11-29 09:20:00');
        $this->createSignup(
            $operation,
            $this->createVolunteerWithProfile('Cancelled Volunteer', 'cancelled@example.com'),
            Signup::STATUS_CANCELLED,
        );

        $this->actingAs($admin)
            ->getJson("/api/operations/{$operation->id}/signups?per_page=1&page=2")
            ->assertOk()
            ->assertExactJson([
                'data' => [[
                    'user_id' => $secondVolunteer->id,
                    'name' => 'Maria Santos',
                    'email' => 'maria@example.com',
                    'contact_number' => '09171234567',
                    'address_area' => 'Zone 1, Santolan',
                    'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
                    'skills' => [[
                        'id' => $skill->id,
                        'name' => 'First Aid',
                        'category' => 'Medical',
                    ]],
                    'status' => Signup::STATUS_SIGNED_UP,
                    'acknowledged_at' => '2026-11-29T09:20:00+08:00',
                    'reminder_version' => '1.1',
                ]],
                'message' => 'OK',
                'meta' => [
                    'page' => 2,
                    'per_page' => 1,
                    'total' => 2,
                    'last_page' => 2,
                ],
            ]);
    }

    public function test_admin_removes_signup_before_start_and_frees_slot_availability_and_same_day_allowance(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $volunteer = $this->createVolunteerWithProfile();
        $operation = $this->createOperation(volunteerSlots: 1);
        $signup = $this->createSignup($operation, $volunteer);
        $anotherOperation = $this->createOperation('2026-11-29 14:00:00');

        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.30'])
            ->deleteJson("/api/operations/{$operation->id}/signups/{$volunteer->id}")
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'operation_id' => $operation->id,
                    'user_id' => $volunteer->id,
                    'status' => Signup::STATUS_CANCELLED,
                ],
                'message' => 'Volunteer removed from operation.',
            ]);

        $this->assertSame(Signup::STATUS_CANCELLED, $signup->fresh()->status);
        $this->assertSame(
            VolunteerProfile::AVAILABILITY_AVAILABLE,
            $volunteer->volunteerProfile->fresh()->availability,
        );
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'signup_removed',
            'module' => 'operations',
            'ip_address' => '203.0.113.30',
        ]);

        $this->actingAs($volunteer)
            ->postJson("/api/operations/{$anotherOperation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated();

        $replacementVolunteer = $this->createVolunteerWithProfile('Replacement Volunteer', 'replacement@example.com');
        $this->actingAs($replacementVolunteer)
            ->postJson("/api/operations/{$operation->id}/signup", [
                'safety_acknowledged' => true,
                'reminder_version' => '1.0',
            ])
            ->assertCreated();

        $this->assertSame(1, $operation->activeSignups()->count());
    }

    public function test_both_admin_signup_routes_require_authentication(): void
    {
        $operation = $this->createOperation();

        $this->getJson("/api/operations/{$operation->id}/signups")->assertUnauthorized();
        $this->deleteJson("/api/operations/{$operation->id}/signups/1")->assertUnauthorized();
    }

    public function test_both_admin_signup_routes_forbid_volunteers_and_unauthorized_or_disabled_admins(): void
    {
        $operation = $this->createOperation();
        $volunteer = $this->createVolunteerWithProfile();
        $volunteerSignup = $this->createSignup($operation, $volunteer);
        $this->createAcknowledgment($volunteerSignup, '1.0', '2026-11-29 09:10:00');

        $approvedVolunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $adminWithoutPermission = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledAdmin = $this->createAdminWithOperationPermission(['is_active' => false]);

        foreach ([$approvedVolunteer, $adminWithoutPermission, $disabledAdmin] as $user) {
            $this->actingAs($user)
                ->getJson("/api/operations/{$operation->id}/signups")
                ->assertForbidden();

            $this->deleteJson("/api/operations/{$operation->id}/signups/{$volunteer->id}")
                ->assertForbidden();
        }
    }

    public function test_admin_signup_routes_return_not_found_for_missing_operation_or_active_signup(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $operation = $this->createOperation();
        $volunteer = $this->createVolunteerWithProfile();

        $this->actingAs($admin)
            ->getJson('/api/operations/99999/signups')
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');

        $this->getJson("/api/operations/{$operation->id}/signups")->assertOk();

        $this->deleteJson('/api/operations/99999/signups/'.$volunteer->id)
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');

        $this->deleteJson("/api/operations/{$operation->id}/signups/{$volunteer->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    public function test_signup_list_validates_page_and_per_page(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $operation = $this->createOperation();

        $this->actingAs($admin)
            ->getJson("/api/operations/{$operation->id}/signups?page=0")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);

        $this->getJson("/api/operations/{$operation->id}/signups?per_page=51")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_admin_cannot_remove_signup_after_operation_starts(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $volunteer = $this->createVolunteerWithProfile();
        $operation = $this->createOperation('2026-11-29 09:00:00');
        $this->createSignup($operation, $volunteer);

        $this->actingAs($admin)
            ->deleteJson("/api/operations/{$operation->id}/signups/{$volunteer->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['operation']);

        $this->assertDatabaseHas('signups', [
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(
        string $startsAt = '2026-11-29 12:00:00',
        int $volunteerSlots = 5,
    ): Operation {
        $start = Carbon::parse($startsAt, 'Asia/Manila')->utc();

        return Operation::create([
            'title' => 'Santolan Operation',
            'description' => 'Dummy operation details.',
            'location' => 'Santolan Multi-Purpose Hall',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(4),
            'volunteer_slots' => $volunteerSlots,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ]);
    }

    private function createVolunteerWithProfile(
        string $name = 'Juan Dela Cruz',
        string $email = 'juan@example.com',
    ): User {
        $volunteer = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION,
        ]);

        return $volunteer;
    }

    private function createAdminWithOperationPermission(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);

        return $admin;
    }

    private function createSignup(
        Operation $operation,
        User $volunteer,
        string $status = Signup::STATUS_SIGNED_UP,
    ): Signup {
        return $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => $status,
            'created_at' => now(),
        ]);
    }

    private function createAcknowledgment(Signup $signup, string $version, string $acknowledgedAt): void
    {
        $signup->safetyAcknowledgment()->create([
            'reminder_version' => $version,
            'acknowledged_at' => Carbon::parse($acknowledgedAt, 'Asia/Manila')->utc(),
        ]);
    }
}
