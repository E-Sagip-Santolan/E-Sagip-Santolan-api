<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InputValidationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const ONE_BY_ONE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    public function test_register_enforces_case_insensitive_email_name_phone_birthdate_password_and_xss_cleaning(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $rawPng = base64_decode(self::ONE_BY_ONE_PNG, true);

        User::factory()->create([
            'email' => 'juan.cruz@example.com',
            'role' => User::ROLE_VOLUNTEER,
        ]);

        // 1. Mixed-case duplicate email + invalid name + invalid phone + impossible birthdate + email-in-password -> 422
        $this->post('/api/register', [
            'name' => 'Juan 1234',
            'email' => '  JUAN.CRUZ@EXAMPLE.COM  ',
            'password' => 'juan.cruz99',
            'password_confirmation' => 'juan.cruz99',
            'contact_number' => 'not-a-phone',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '1800-01-01',
            'is_resident' => true,
            'consent' => true,
            'valid_id' => UploadedFile::fake()->createWithContent('id.png', $rawPng),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password', 'contact_number', 'birthdate']);

        // 2. Valid Filipino name, formatted E.164 phone, and HTML tags in free-text -> 201 with sanitized/normalized data
        $this->post('/api/register', [
            'name' => "Ma. Niño O'Brien-Cruz",
            'email' => '  Nino.Cruz@Example.com  ',
            'password' => 'SafePass123',
            'password_confirmation' => 'SafePass123',
            'contact_number' => '+63 917-123-4567',
            'address_area' => '<script>alert(1)</script>Zone 2, <b>Santolan</b>',
            'birthdate' => '1999-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'training' => '<img src=x onerror=alert(1)>Red Cross Training',
            'skills' => [$skill->id],
            'consent' => true,
            'valid_id' => UploadedFile::fake()->createWithContent('id.png', $rawPng),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.user.name', "Ma. Niño O'Brien-Cruz")
            ->assertJsonPath('data.user.email', 'nino.cruz@example.com');

        $profile = VolunteerProfile::query()->latest('id')->firstOrFail();
        $this->assertSame('+639171234567', $profile->contact_number);
        $this->assertSame('Zone 2, Santolan', $profile->address_area);
        $this->assertSame('Red Cross Training', $profile->training);
    }

    public function test_profile_update_change_password_and_reset_password_enforce_hardened_rules(): void
    {
        Mail::fake();

        $volunteer = User::factory()->create([
            'name' => 'Maria Santos',
            'email' => 'maria.santos@example.com',
            'password' => 'CurrentPass123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '1998-03-10',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
        ]);

        // Unauthenticated profile update -> 401
        $this->putJson('/api/me', ['name' => 'Maria Santos'])->assertUnauthorized();

        Sanctum::actingAs($volunteer);

        // Invalid name & phone on profile update -> 422
        $this->putJson('/api/me', [
            'name' => 'Maria 99',
            'contact_number' => 'abc',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'contact_number']);

        // Formatted phone normalized and XSS stripped on profile update -> 200
        $this->putJson('/api/me', [
            'contact_number' => '0917-555-8899',
            'address_area' => '<b>Zone 3</b>, Santolan',
        ])->assertOk()
            ->assertJsonPath('data.profile.contact_number', '09175558899')
            ->assertJsonPath('data.profile.address_area', 'Zone 3, Santolan');

        // Change password containing email local-part -> 422
        $this->postJson('/api/me/change-password', [
            'current_password' => 'CurrentPass123',
            'password' => 'maria.santos2026',
            'password_confirmation' => 'maria.santos2026',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        // Reset password containing email local-part -> 422
        $this->postJson('/api/forgot-password', ['email' => 'maria.santos@example.com'])->assertOk();
        $code = Mail::sent(PasswordResetCodeMail::class)->last()->code;

        $this->postJson('/api/reset-password', [
            'email' => 'maria.santos@example.com',
            'code' => $code,
            'password' => 'MyMaria.Santos99',
            'password_confirmation' => 'MyMaria.Santos99',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_admin_creation_and_operation_slot_caps_enforce_hardened_rules(): void
    {
        $superadmin = User::factory()->create([
            'name' => 'Pedro Reyes',
            'email' => 'superadmin@example.com',
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        // Volunteer cannot create operations -> 403
        Sanctum::actingAs($volunteer);
        $this->postJson('/api/operations', [
            'title' => 'Relief Packing',
            'location' => 'Covered Court',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDay()->addHours(2)->toIso8601String(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Wear boots.',
        ])->assertForbidden();

        Sanctum::actingAs($superadmin);

        // Mixed-case duplicate email + numeric admin name + email-in-password -> 422
        $this->postJson('/api/admins', [
            'name' => 'Admin 007',
            'email' => 'SUPERADMIN@EXAMPLE.COM',
            'password' => 'superadmin99',
            'role' => User::ROLE_ADMIN,
            'permissions' => [AdminPermission::OPERATION_MANAGEMENT],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password']);

        // volunteer_slots > 1000 rejected on create -> 422
        $this->postJson('/api/operations', [
            'title' => '<script>bad()</script>Flood Relief',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDay()->addHours(3)->toIso8601String(),
            'volunteer_slots' => 1001,
            'safety_reminder' => 'Bring gloves.',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['volunteer_slots']);

        // Valid operation strips XSS tags and accepts <= 1000 slots -> 201
        $created = $this->postJson('/api/operations', [
            'title' => '<script>bad()</script>Flood Relief',
            'description' => '<b>Help</b> distribute relief packs.',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDay()->addHours(3)->toIso8601String(),
            'volunteer_slots' => 50,
            'safety_reminder' => 'Bring gloves.',
        ])->assertCreated()
            ->assertJsonPath('data.title', 'Flood Relief')
            ->assertJsonPath('data.description', 'Help distribute relief packs.');

        $operation = Operation::findOrFail($created->json('data.id'));

        // volunteer_slots > 1000 rejected on update -> 422
        $this->putJson("/api/operations/{$operation->id}", [
            'volunteer_slots' => 5000,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['volunteer_slots']);

        // Past starts_at rejected on create -> 422
        $this->postJson('/api/operations', [
            'title' => 'Past Operation',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->subHour()->toIso8601String(),
            'ends_at' => now()->addHours(2)->toIso8601String(),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Bring gloves.',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);

        // Rescheduling an operation into the past rejected -> 422
        $this->putJson("/api/operations/{$operation->id}", [
            'starts_at' => now()->subMinutes(30)->toIso8601String(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['starts_at']);

        // Ongoing operation (existing starts_at already in the past) can still be updated -> 200
        $ongoing = Operation::create([
            'title' => 'Ongoing Operation',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHours(3),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Bring gloves.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
            'checkin_code' => '654321',
            'created_by' => $superadmin->id,
        ]);

        $this->putJson("/api/operations/{$ongoing->id}", [
            'title' => 'Ongoing Operation Updated',
            'volunteer_slots' => 15,
        ])->assertOk()
            ->assertJsonPath('data.title', 'Ongoing Operation Updated')
            ->assertJsonPath('data.volunteer_slots', 15);
    }
}
