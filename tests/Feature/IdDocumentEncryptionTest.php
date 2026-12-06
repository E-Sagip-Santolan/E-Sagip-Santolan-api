<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IdDocumentEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const ONE_BY_ONE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    public function test_register_and_resubmit_encrypt_valid_id_at_rest_and_admin_streams_decrypted_bytes(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $rawBytes = base64_decode(self::ONE_BY_ONE_PNG, true);

        $registerResponse = $this->post('/api/register', [
            'name' => 'Juan Dela Cruz',
            'email' => 'juan.encrypted@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'skills' => [$skill->id],
            'consent' => true,
            'policy_version' => '1.1',
            'valid_id' => UploadedFile::fake()->createWithContent('id.png', $rawBytes),
        ], ['Accept' => 'application/json'])->assertCreated();

        $volunteer = User::where('email', 'juan.encrypted@example.com')->firstOrFail();
        $storedCiphertext = (string) $volunteer->volunteerProfile->id_document_data;

        $this->assertTrue(VolunteerProfile::isEncryptedPayload($storedCiphertext));
        $this->assertNotSame(self::ONE_BY_ONE_PNG, $storedCiphertext);
        $this->assertStringNotContainsString(self::ONE_BY_ONE_PNG, $storedCiphertext);

        // Authorized admin decrypts and receives original bytes; unauthorized calls are blocked.
        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")->assertUnauthorized();

        Sanctum::actingAs($volunteer);
        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")->assertForbidden();

        $admin = $this->createApprovalAdmin();
        Sanctum::actingAs($admin);

        $stream = $this->get("/api/volunteers/{$volunteer->id}/id-document");
        $stream->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($rawBytes, $stream->getContent());

        // Reject and resubmit with a fresh ID -> new encrypted payload replaces the old one.
        $volunteer->update([
            'status' => User::STATUS_REJECTED,
            'rejection_reason' => 'Blurry photo.',
        ]);

        Sanctum::actingAs($volunteer);
        $this->post('/api/me/resubmit', [
            'valid_id' => UploadedFile::fake()->createWithContent('new-id.png', $rawBytes),
        ], ['Accept' => 'application/json'])->assertOk();

        $newCiphertext = (string) $volunteer->fresh()->volunteerProfile->id_document_data;
        $this->assertTrue(VolunteerProfile::isEncryptedPayload($newCiphertext));
        $this->assertNotSame($storedCiphertext, $newCiphertext);

        Sanctum::actingAs($admin);
        $resubmittedStream = $this->get("/api/volunteers/{$volunteer->id}/id-document")->assertOk();
        $this->assertSame($rawBytes, $resubmittedStream->getContent());
    }

    public function test_tampered_encrypted_id_payload_returns_404_instead_of_leaking_ciphertext(): void
    {
        $admin = $this->createApprovalAdmin();
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        $tampered = base64_encode(json_encode([
            'iv' => base64_encode(str_repeat('a', 16)),
            'value' => base64_encode('corrupted-ciphertext'),
            'mac' => str_repeat('0', 64),
        ], JSON_THROW_ON_ERROR));

        $volunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => $tampered,
            'id_document_mime' => 'image/png',
            'id_document_size' => 68,
            'id_document_uploaded_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/volunteers/{$volunteer->id}/id-document")
            ->assertNotFound()
            ->assertJsonPath('message', 'Not found.');
    }

    public function test_backfill_command_encrypts_legacy_plaintext_ids_and_skips_already_encrypted(): void
    {
        $rawBytes = base64_decode(self::ONE_BY_ONE_PNG, true);

        $legacyVolunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);
        $legacyProfile = $legacyVolunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => self::ONE_BY_ONE_PNG,
            'id_document_mime' => 'image/png',
            'id_document_size' => strlen($rawBytes),
            'id_document_uploaded_at' => now(),
        ]);

        $alreadyEncrypted = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $encryptedPayload = VolunteerProfile::encryptDocumentBinary($rawBytes);
        $alreadyEncrypted->volunteerProfile()->create([
            'contact_number' => '09177654321',
            'address_area' => 'Zone 2, Santolan',
            'birthdate' => '1999-03-10',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => $encryptedPayload,
            'id_document_mime' => 'image/png',
            'id_document_size' => strlen($rawBytes),
            'id_document_uploaded_at' => now(),
        ]);

        // Dry run counts without modifying the database.
        $this->artisan('esagip:encrypt-id-documents', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN] Legacy valid IDs encrypted: 1')
            ->expectsOutputToContain('[DRY RUN] Already encrypted skipped: 1')
            ->assertSuccessful();

        $this->assertSame(self::ONE_BY_ONE_PNG, $legacyProfile->fresh()->id_document_data);

        // Live backfill encrypts legacy row and leaves already-encrypted row untouched.
        $this->artisan('esagip:encrypt-id-documents')
            ->expectsOutputToContain('Legacy valid IDs encrypted: 1')
            ->expectsOutputToContain('Already encrypted skipped: 1')
            ->assertSuccessful();

        $migratedRaw = (string) $legacyProfile->fresh()->id_document_data;
        $this->assertTrue(VolunteerProfile::isEncryptedPayload($migratedRaw));
        $this->assertSame($rawBytes, $legacyProfile->fresh()->decodeIdDocumentBinary());
        $this->assertSame($encryptedPayload, $alreadyEncrypted->fresh()->volunteerProfile->id_document_data);

        // Second run is idempotent.
        $this->artisan('esagip:encrypt-id-documents')
            ->expectsOutputToContain('Legacy valid IDs encrypted: 0')
            ->expectsOutputToContain('Already encrypted skipped: 2')
            ->assertSuccessful();
    }

    private function createApprovalAdmin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        return $admin;
    }
}
