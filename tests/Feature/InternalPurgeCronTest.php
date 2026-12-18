<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternalPurgeCronTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-08 02:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_internal_purge_fails_closed_when_secret_is_unset_missing_or_invalid(): void
    {
        config(['services.cron.secret' => '']);

        $this->postJson('/api/internal/purge-expired-data')
            ->assertUnauthorized();

        $this->withHeader('X-Cron-Secret', 'any-secret')
            ->postJson('/api/internal/purge-expired-data')
            ->assertUnauthorized();

        config(['services.cron.secret' => 'test-cron-secret-value']);

        $this->postJson('/api/internal/purge-expired-data')
            ->assertUnauthorized();

        $this->withHeader('X-Cron-Secret', 'wrong-secret')
            ->postJson('/api/internal/purge-expired-data')
            ->assertUnauthorized();
    }

    public function test_internal_purge_runs_retention_command_with_valid_secret_and_logs_audit_entry(): void
    {
        config(['services.cron.secret' => 'test-cron-secret-value']);

        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'approved_at' => now()->subDays(31),
            'is_active' => true,
            'last_login_at' => now(),
        ]);

        VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-01-01',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => VolunteerProfile::encryptDocumentBinary('fake-id-image'),
            'id_document_mime' => 'image/png',
            'id_document_size' => 13,
            'id_document_uploaded_at' => now()->subDays(31),
        ]);

        $this->withHeader('X-Cron-Secret', 'test-cron-secret-value')
            ->postJson('/api/internal/purge-expired-data')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'command' => 'esagip:purge-expired-data',
                    'exit_code' => 0,
                ],
                'message' => 'Retention purge completed.',
            ]);

        $profile = $volunteer->volunteerProfile()->firstOrFail();
        $this->assertNotNull($profile->id_document_data);
        $this->assertNotNull($profile->id_document_uploaded_at);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'data_retention_purge',
            'module' => 'System',
        ]);
    }

    public function test_internal_purge_enforces_rate_limit(): void
    {
        config(['services.cron.secret' => 'test-cron-secret-value']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/internal/purge-expired-data')->assertUnauthorized();
        }

        $this->postJson('/api/internal/purge-expired-data')->assertStatus(429);
    }
}
