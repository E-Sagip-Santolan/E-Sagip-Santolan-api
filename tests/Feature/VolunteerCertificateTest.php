<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use App\Models\VolunteerCertificate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VolunteerCertificateTest extends TestCase
{
    use RefreshDatabase;

    public function test_certificates_table_schema_and_unique_code(): void
    {
        $this->assertTrue(Schema::hasColumns('volunteer_certificates', [
            'id', 'user_id', 'code', 'total_hours', 'operations_count', 'issued_at', 'hmac_signature',
        ]));
        $this->assertTrue(Schema::hasIndex('volunteer_certificates', ['code'], 'unique'));
        $this->assertTrue(Schema::hasIndex('volunteer_certificates', ['user_id', 'issued_at']));
    }

    public function test_digital_id_shows_confirmed_summary_without_private_data(): void
    {
        $volunteer = $this->createVolunteer('Juan Dela Cruz');
        $this->confirmedAttendance($volunteer, 2);
        $this->confirmedAttendance($volunteer, 3);

        // Pending and rejected records must not count.
        $this->attendance($volunteer, Attendance::STATUS_PENDING, 5);
        $this->attendance($volunteer, Attendance::STATUS_REJECTED, 5);

        Sanctum::actingAs($volunteer);

        $this->getJson('/api/me/digital-id')
            ->assertOk()
            ->assertJsonPath('data.id_number', 'ESG-'.str_pad((string) $volunteer->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('data.name', 'Juan Dela Cruz')
            ->assertJsonPath('data.total_hours', 5)
            ->assertJsonPath('data.operations_count', 2)
            ->assertJsonPath('data.latest_certificate_code', null)
            ->assertJsonMissingPath('data.birthdate')
            ->assertJsonMissingPath('data.contact_number');
    }

    public function test_volunteer_can_issue_certificate_and_it_is_idempotent_for_same_totals(): void
    {
        $volunteer = $this->createVolunteer('Juan Dela Cruz');
        $this->confirmedAttendance($volunteer, 4);

        Sanctum::actingAs($volunteer);

        $first = $this->postJson('/api/me/certificates')
            ->assertCreated()
            ->assertJsonPath('data.total_hours', '4.00')
            ->assertJsonPath('data.operations_count', 1)
            ->assertJsonPath('message', 'Certificate issued.');

        $code = $first->json('data.code');
        $this->assertSame(12, strlen($code));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'certificate_issued',
            'module' => 'Certificates',
        ]);

        $this->postJson('/api/me/certificates')
            ->assertOk()
            ->assertJsonPath('data.code', $code)
            ->assertJsonPath('message', 'Your certificate is already up to date.');

        $this->assertSame(1, VolunteerCertificate::count());

        // New confirmed hours produce a new certificate.
        $this->confirmedAttendance($volunteer, 2);
        $second = $this->postJson('/api/me/certificates')
            ->assertCreated()
            ->assertJsonPath('data.total_hours', '6.00')
            ->assertJsonPath('data.operations_count', 2);

        $this->assertNotSame($code, $second->json('data.code'));

        $this->getJson('/api/me/certificates')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', $second->json('data.code'));

        $this->getJson('/api/me/digital-id')
            ->assertOk()
            ->assertJsonPath('data.latest_certificate_code', $second->json('data.code'));
    }

    public function test_certificate_requires_confirmed_hours(): void
    {
        $volunteer = $this->createVolunteer('Juan Dela Cruz');
        $this->attendance($volunteer, Attendance::STATUS_PENDING, 3);

        Sanctum::actingAs($volunteer);

        $this->postJson('/api/me/certificates')->assertStatus(422);
        $this->assertSame(0, VolunteerCertificate::count());
    }

    public function test_public_verification_returns_masked_name_and_valid_flag(): void
    {
        $volunteer = $this->createVolunteer('Juan Santos Dela Cruz');
        $this->confirmedAttendance($volunteer, 4);

        Sanctum::actingAs($volunteer);
        $code = $this->postJson('/api/me/certificates')->json('data.code');

        // The verification route is public and never requires a token.
        $this->withHeaders([])->getJson("/api/verify/certificates/{$code}")
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.volunteer_name', 'Juan C.')
            ->assertJsonPath('data.total_hours', '4.00')
            ->assertJsonPath('data.operations_count', 1)
            ->assertJsonPath('data.issuer', 'Barangay Santolan BDRRMC')
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.user_id');

        // Lowercase code is accepted.
        $this->getJson('/api/verify/certificates/'.strtolower($code))
            ->assertOk()
            ->assertJsonPath('data.valid', true);
    }

    public function test_verification_detects_tampered_certificate_and_unknown_code(): void
    {
        $volunteer = $this->createVolunteer('Juan Dela Cruz');
        $this->confirmedAttendance($volunteer, 4);

        Sanctum::actingAs($volunteer);
        $code = $this->postJson('/api/me/certificates')->json('data.code');

        DB::table('volunteer_certificates')->where('code', $code)->update(['total_hours' => 400]);

        $this->getJson("/api/verify/certificates/{$code}")
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('message', 'Certificate failed signature verification.')
            ->assertJsonMissingPath('data.total_hours');

        $this->getJson('/api/verify/certificates/ZZZZZZZZZZZZ')
            ->assertNotFound()
            ->assertJsonPath('data.valid', false);

        $this->getJson('/api/verify/certificates/bad')->assertNotFound();
    }

    public function test_browser_verification_renders_html_for_valid_tampered_and_missing_codes(): void
    {
        $volunteer = $this->createVolunteer('Juan Santos Dela Cruz');
        $this->confirmedAttendance($volunteer, 4);

        Sanctum::actingAs($volunteer);
        $code = $this->postJson('/api/me/certificates')->json('data.code');

        $htmlHeaders = ['Accept' => 'text/html'];

        $this->withHeaders($htmlHeaders)
            ->get("/api/verify/certificates/{$code}")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('Verified Authentic')
            ->assertSee('Juan C.')
            ->assertSee($code)
            ->assertSee('4.00 hrs')
            ->assertSee('Barangay Santolan BDRRMC')
            ->assertDontSee('Dela Cruz');

        $this->withHeaders($htmlHeaders)
            ->get('/api/verify/certificates/ZZZZZZZZZZZZ')
            ->assertNotFound()
            ->assertSee('Certificate Not Found')
            ->assertSee('ZZZZZZZZZZZZ');

        DB::table('volunteer_certificates')->where('code', $code)->update(['total_hours' => 400]);

        $this->withHeaders($htmlHeaders)
            ->get("/api/verify/certificates/{$code}")
            ->assertOk()
            ->assertSee('Verification Failed')
            ->assertSee('Certificate failed signature verification.')
            ->assertDontSee('400 hrs');
    }

    public function test_endpoints_require_approved_volunteer(): void
    {
        $this->getJson('/api/me/digital-id')->assertUnauthorized();
        $this->getJson('/api/me/certificates')->assertUnauthorized();
        $this->postJson('/api/me/certificates')->assertUnauthorized();

        $pending = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        Sanctum::actingAs($pending);

        $this->getJson('/api/me/digital-id')->assertForbidden();
        $this->getJson('/api/me/certificates')->assertForbidden();
        $this->postJson('/api/me/certificates')->assertForbidden();
    }

    public function test_certificates_are_scoped_to_their_owner(): void
    {
        $owner = $this->createVolunteer('Juan Dela Cruz');
        $other = $this->createVolunteer('Maria Reyes');
        $this->confirmedAttendance($owner, 4);

        Sanctum::actingAs($owner);
        $this->postJson('/api/me/certificates')->assertCreated();

        Sanctum::actingAs($other);
        $this->getJson('/api/me/certificates')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/me/certificates')->assertStatus(422);
    }

    private function createVolunteer(string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
    }

    private function confirmedAttendance(User $volunteer, int $hours): Attendance
    {
        return $this->attendance($volunteer, Attendance::STATUS_CONFIRMED, $hours);
    }

    private function attendance(User $volunteer, string $status, int $hours): Attendance
    {
        $start = Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila')->utc();

        $operation = Operation::create([
            'title' => 'Relief Operation '.uniqid(),
            'location' => 'Santolan Covered Court',
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(8),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow safety rules.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_COMPLETED,
        ]);

        $signup = Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => $start->copy()->subDay(),
        ]);

        return Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => $start,
            'checkout_at' => $start->copy()->addHours($hours),
            'status' => $status,
            'source' => Attendance::SOURCE_APP,
        ]);
    }
}
