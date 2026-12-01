<?php

namespace Tests\Feature;

use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResubmitRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const ONE_BY_ONE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function fakeValidId(string $filename = 'new-id.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $filename,
            base64_decode(self::ONE_BY_ONE_PNG, true),
        );
    }

    private function createVolunteerWithStatus(string $status, bool $withExistingId = true, bool $isActive = true): User
    {
        $user = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan+'.uniqid().'@example.com',
            'role' => User::ROLE_VOLUNTEER,
            'status' => $status,
            'is_active' => $isActive,
            'rejection_reason' => $status === User::STATUS_REJECTED ? 'Blurry ID photo.' : null,
            'approved_at' => $status === User::STATUS_APPROVED ? now() : null,
        ]);

        $user->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'training' => 'Old training',
            'id_document_data' => $withExistingId ? base64_encode('old-id-bytes') : null,
            'id_document_mime' => $withExistingId ? 'image/png' : null,
            'id_document_size' => $withExistingId ? 12 : null,
            'id_document_uploaded_at' => $withExistingId ? now()->subDay() : null,
        ]);

        return $user;
    }

    public function test_rejected_volunteer_can_resubmit_updated_details_and_new_valid_id(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $volunteer = $this->createVolunteerWithStatus(User::STATUS_REJECTED);

        Sanctum::actingAs($volunteer);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.71'])
            ->post('/api/me/resubmit', [
                'name' => 'Juan D. Cruz',
                'contact_number' => '09179998888',
                'address_area' => 'Zone 2, Tawiran St., Santolan',
                'birthdate' => '1999-08-20',
                'is_resident' => 'true',
                'availability' => 'unavailable',
                'training' => 'Red Cross Basic First Aid (2025)',
                'skills' => [$skill->id],
                'valid_id' => $this->fakeValidId(),
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Juan D. Cruz')
            ->assertJsonPath('data.status', User::STATUS_PENDING)
            ->assertJsonPath('data.rejection_reason', null)
            ->assertJsonPath('data.profile.contact_number', '09179998888')
            ->assertJsonPath('data.profile.address_area', 'Zone 2, Tawiran St., Santolan')
            ->assertJsonPath('data.profile.birthdate', '1999-08-20')
            ->assertJsonPath('data.profile.availability', 'unavailable')
            ->assertJsonPath('data.profile.skills.0.id', $skill->id)
            ->assertJsonPath('message', 'Registration resubmitted. Waiting for admin approval.');

        $volunteer->refresh()->load('volunteerProfile');
        $this->assertSame(User::STATUS_PENDING, $volunteer->status);
        $this->assertNull($volunteer->rejection_reason);
        $this->assertSame('image/png', $volunteer->volunteerProfile->id_document_mime);
        $this->assertNotSame(base64_encode('old-id-bytes'), $volunteer->volunteerProfile->id_document_data);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'registration_resubmitted',
            'module' => 'Volunteers',
            'ip_address' => '203.0.113.71',
        ]);
    }

    public function test_rejected_volunteer_with_existing_id_can_resubmit_without_reuploading_id(): void
    {
        $volunteer = $this->createVolunteerWithStatus(User::STATUS_REJECTED, withExistingId: true);
        Sanctum::actingAs($volunteer);

        $this->postJson('/api/me/resubmit', [
            'address_area' => 'Zone 3, Santolan',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', User::STATUS_PENDING)
            ->assertJsonPath('data.rejection_reason', null)
            ->assertJsonPath('data.profile.address_area', 'Zone 3, Santolan');
    }

    public function test_resubmit_requires_authentication(): void
    {
        $this->postJson('/api/me/resubmit', [])->assertUnauthorized();
    }

    public function test_resubmit_forbids_admins_and_disabled_volunteers(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledVolunteer = $this->createVolunteerWithStatus(User::STATUS_REJECTED, isActive: false);

        foreach ([$admin, $disabledVolunteer] as $caller) {
            Sanctum::actingAs($caller);
            $this->postJson('/api/me/resubmit', [])->assertForbidden();
        }
    }

    public function test_resubmit_returns_409_when_volunteer_is_not_rejected(): void
    {
        foreach ([User::STATUS_PENDING, User::STATUS_APPROVED] as $status) {
            $volunteer = $this->createVolunteerWithStatus($status);
            Sanctum::actingAs($volunteer);

            $this->postJson('/api/me/resubmit', ['name' => 'Updated'])
                ->assertStatus(409)
                ->assertExactJson([
                    'message' => 'Only rejected registrations can be resubmitted.',
                ]);
        }
    }

    public function test_resubmit_validates_fields_manila_age_cutoff_and_missing_id_when_none_stored(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-29T23:51:35Z'));

        try {
            $volunteer = $this->createVolunteerWithStatus(User::STATUS_REJECTED, withExistingId: false);
            Sanctum::actingAs($volunteer);

            $this->post('/api/me/resubmit', [
                'birthdate' => '2008-12-01',
                'is_resident' => 'false',
                'skills' => [99999],
            ], ['Accept' => 'application/json'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors([
                    'birthdate',
                    'is_resident',
                    'skills.0',
                    'valid_id',
                ]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
