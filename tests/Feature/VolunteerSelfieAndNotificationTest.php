<?php

namespace Tests\Feature;

use App\Mail\VolunteerDecisionMail;
use App\Models\AdminPermission;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VolunteerProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VolunteerSelfieAndNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function fakePng(string $name): UploadedFile
    {
        $rawPng = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );

        return UploadedFile::fake()->createWithContent($name, (string) $rawPng);
    }

    public function test_volunteer_registers_with_structured_name_selfie_and_valid_id_and_admin_streams_selfie(): void
    {
        $response = $this->post('/api/register', [
            'first_name' => 'Maria',
            'middle_name' => 'Lopez',
            'last_name' => 'Santos',
            'name_extension' => 'III',
            'email' => 'maria.selfie@example.com',
            'password' => 'StrongPass123',
            'password_confirmation' => 'StrongPass123',
            'contact_number' => '09171234567',
            'address_area' => 'Sitio Tawiran',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'consent' => true,
            'valid_id' => $this->fakePng('valid-id.png'),
            'selfie' => $this->fakePng('selfie.png'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.user.name', 'Maria Lopez Santos III')
            ->assertJsonPath('data.user.first_name', 'Maria')
            ->assertJsonPath('data.user.last_name', 'Santos');

        $volunteer = User::where('email', 'maria.selfie@example.com')->with('volunteerProfile')->firstOrFail();
        $this->assertTrue(VolunteerProfile::isEncryptedPayload((string) $volunteer->volunteerProfile->selfie_data));

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        $this->getJson("/api/volunteers/{$volunteer->id}/selfie")->assertUnauthorized();

        Sanctum::actingAs($volunteer);
        $this->getJson("/api/volunteers/{$volunteer->id}/selfie")->assertForbidden();

        Sanctum::actingAs($admin);
        $this->get("/api/volunteers/{$volunteer->id}/selfie")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'volunteer_selfie_viewed',
            'module' => 'volunteers',
        ]);

        // After 30 days from approval, regular admin gets 403 while superadmin still gets 200.
        $volunteer->forceFill([
            'status' => User::STATUS_APPROVED,
            'approved_at' => now()->subDays(31),
        ])->save();

        $this->getJson("/api/volunteers/{$volunteer->id}/selfie")->assertForbidden();

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($superadmin);
        $this->get("/api/volunteers/{$volunteer->id}/selfie")->assertOk();
    }

    public function test_reject_and_approve_create_bulleted_notifications_send_email_and_support_resubmit(): void
    {
        Mail::fake();

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        $volunteer = User::factory()->create([
            'name' => 'Carlo Reyes',
            'email' => 'carlo@example.com',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);
        $volunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Ilaya',
            'birthdate' => '2000-01-01',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => VolunteerProfile::encryptDocumentBinary('fake-id'),
            'id_document_mime' => 'image/png',
            'id_document_size' => 7,
            'id_document_uploaded_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        // Validation 422 on non-array reasons.
        $this->postJson("/api/volunteers/{$volunteer->id}/reject", [
            'reasons' => 'not-an-array',
        ])->assertUnprocessable()->assertJsonValidationErrors(['reasons']);

        $bullets = [
            'Valid ID photo is blurry; please retake in good lighting.',
            'Selfie does not clearly match the ID photo.',
        ];

        $this->postJson("/api/volunteers/{$volunteer->id}/reject", [
            'reasons' => $bullets,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', User::STATUS_REJECTED)
            ->assertJsonPath('data.rejection_reasons', $bullets);

        Mail::assertSent(VolunteerDecisionMail::class, function (VolunteerDecisionMail $mail) use ($bullets): bool {
            return $mail->hasTo('carlo@example.com')
                && $mail->decision === User::STATUS_REJECTED
                && $mail->bullets === $bullets;
        });

        // Rejected volunteer reads bulleted notification, marks it read, and resubmits with a new selfie.
        Sanctum::actingAs($volunteer);

        $notifList = $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.type', UserNotification::TYPE_VOLUNTEER_REJECTED)
            ->assertJsonPath('data.0.bullets', $bullets);

        $notifId = $notifList->json('data.0.id');

        $this->postJson("/api/notifications/{$notifId}/read")
            ->assertOk()
            ->assertJsonPath('data.id', $notifId);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 0);

        $this->post('/api/me/resubmit', [
            'selfie' => $this->fakePng('clear-selfie.png'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', User::STATUS_PENDING)
            ->assertJsonPath('data.rejection_reasons', []);

        // Admin approves the resubmitted volunteer -> approval notification + email sent.
        Sanctum::actingAs($admin);
        $this->postJson("/api/volunteers/{$volunteer->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', User::STATUS_APPROVED);

        Mail::assertSent(VolunteerDecisionMail::class, function (VolunteerDecisionMail $mail): bool {
            return $mail->hasTo('carlo@example.com')
                && $mail->decision === User::STATUS_APPROVED;
        });

        Sanctum::actingAs($volunteer);
        $this->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked_read', 1);
    }
}
