<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\User;
use App\Models\VolunteerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VolunteerIdDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const ONE_BY_ONE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function createVolunteerWithId(bool $withId = true): User
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        $volunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => $withId ? self::ONE_BY_ONE_PNG : null,
            'id_document_mime' => $withId ? 'image/png' : null,
            'id_document_size' => $withId ? strlen(base64_decode(self::ONE_BY_ONE_PNG, true)) : null,
            'id_document_uploaded_at' => $withId ? now() : null,
        ]);

        return $volunteer;
    }

    public function test_authorized_admin_and_superadmin_can_view_volunteer_id_and_access_is_logged(): void
    {
        $volunteer = $this->createVolunteerWithId(true);

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        Sanctum::actingAs($admin);

        $response = $this->get("/api/volunteers/{$volunteer->id}/id-document");

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(base64_decode(self::ONE_BY_ONE_PNG, true), $response->getContent());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'volunteer_id_viewed',
            'module' => 'volunteers',
            'ip_address' => '127.0.0.1',
        ]);

        // List endpoint exposes has_valid_id flag without leaking raw image data.
        $this->getJson('/api/volunteers')
            ->assertStatus(200)
            ->assertJsonPath('data.0.has_valid_id', true)
            ->assertJsonMissingPath('data.0.id_document_data');
    }

    public function test_id_document_returns_401_when_unauthenticated(): void
    {
        $volunteer = $this->createVolunteerWithId(true);

        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")
            ->assertStatus(401)
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_id_document_returns_403_for_volunteers_unauthorized_admins_and_disabled_admins(): void
    {
        $volunteer = $this->createVolunteerWithId(true);

        // Volunteer (even viewing their own or another volunteer's via admin route)
        Sanctum::actingAs($volunteer);
        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")->assertStatus(403);

        // Admin without volunteer_approvals
        $otherAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $otherAdmin->adminPermissions()->create(['permission' => AdminPermission::OPERATION_MANAGEMENT]);
        Sanctum::actingAs($otherAdmin);
        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")->assertStatus(403);

        // Disabled admin with volunteer_approvals
        $disabledAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
        ]);
        $disabledAdmin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);
        Sanctum::actingAs($disabledAdmin);
        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")->assertStatus(403);
    }

    public function test_id_document_returns_404_when_volunteer_or_document_is_missing(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $volunteerWithoutId = $this->createVolunteerWithId(false);

        Sanctum::actingAs($superadmin);

        $this->getJson('/api/volunteers/99999/id-document')->assertStatus(404);
        $this->getJson("/api/volunteers/{$volunteerWithoutId->id}/id-document")->assertStatus(404);
    }

    public function test_regular_admin_cannot_view_id_document_after_30_days_but_superadmin_can(): void
    {
        $volunteer = $this->createVolunteerWithId(true);
        $volunteer->forceFill([
            'status' => User::STATUS_APPROVED,
            'approved_at' => now()->subDays(31),
        ])->save();

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);
        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")
            ->assertStatus(403)
            ->assertJsonPath(
                'message',
                'This ID document is past the 30-day administrative review window; only the Superadmin can view archived ID records.',
            );

        Sanctum::actingAs($superadmin);
        $this->get("/api/volunteers/{$volunteer->id}/id-document")->assertOk();
    }
}
