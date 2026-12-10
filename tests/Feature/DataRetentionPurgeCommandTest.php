<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataRetentionPurgeCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 02:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_dry_run_previews_counts_without_modifying_records(): void
    {
        $approvedExpiredId = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'approved_at' => now()->subDays(31),
        ]);
        $softDeletedExpired = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(61),
            'deletion_requested_at' => now()->subDays(61),
        ]);
        $sleeping = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'last_login_at' => now()->subMonths(13),
        ]);
        $oldCompletedOp = $this->createOperation('Old Relief', Operation::STATUS_COMPLETED, now()->subDays(95), now()->subDays(91));
        $oldLog = ActivityLog::create([
            'action' => 'login',
            'module' => 'auth',
            'details' => 'Legacy log',
            'created_at' => now()->subYears(2)->subDay(),
        ]);

        $this->artisan('esagip:purge-expired-data', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN] Expired valid IDs purged (>30 days): 0')
            ->expectsOutputToContain('[DRY RUN] Soft-deleted volunteers archived (>60 days): 1')
            ->expectsOutputToContain('[DRY RUN] Inactive volunteers archived (>12 months): 1')
            ->expectsOutputToContain('[DRY RUN] Completed/cancelled operations archived (>90 days): 1')
            ->expectsOutputToContain('[DRY RUN] Activity logs deleted (>2 years): 1')
            ->assertSuccessful();

        // Dry run must leave every record untouched and write no purge audit log.
        $this->assertNotNull($approvedExpiredId->fresh()->volunteerProfile->id_document_data);
        $this->assertNull($softDeletedExpired->fresh()->anonymized_at);
        $this->assertNull($sleeping->fresh()->archived_at);
        $this->assertNull($oldCompletedOp->fresh()->archived_at);
        $this->assertDatabaseHas('activity_logs', ['id' => $oldLog->id]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'data_retention_purge']);
    }

    public function test_purge_enforces_all_five_ra_10173_retention_rules_and_is_idempotent(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);

        // Rule 1: Valid IDs (>30 days approved/rejected cleared; pending & recent kept).
        $approvedOld = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'approved_at' => now()->subDays(31),
            'last_login_at' => now()->subDays(5),
        ]);
        $rejectedOld = $this->createVolunteerWithProfile([
            'status' => User::STATUS_REJECTED,
            'last_login_at' => now()->subDays(10),
        ]);
        DB::table('users')->where('id', $rejectedOld->id)->update(['updated_at' => now()->subDays(35)]);

        $pendingOld = $this->createVolunteerWithProfile([
            'status' => User::STATUS_PENDING,
            'last_login_at' => now()->subDays(5),
        ]);
        DB::table('users')->where('id', $pendingOld->id)->update(['updated_at' => now()->subDays(45)]);

        $approvedRecent = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'approved_at' => now()->subDays(10),
            'last_login_at' => now()->subDays(2),
        ]);

        // Rule 2: Soft-deleted volunteers (>60 days anonymized while preserving attendance; <60 days kept).
        $deletedExpired = $this->createVolunteerWithProfile([
            'name' => 'Purge Candidate',
            'email' => 'purge.candidate@example.com',
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(61),
            'deletion_requested_at' => now()->subDays(61),
        ]);
        $deletedExpired->skills()->attach($skill);

        $deletedWithinWindow = $this->createVolunteerWithProfile([
            'name' => 'Recoverable Resident',
            'email' => 'recoverable@example.com',
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(25),
            'deletion_requested_at' => now()->subDays(25),
        ]);

        // Already-anonymized user should be ignored on purge runs.
        $alreadyAnonymized = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'name' => 'Deleted Volunteer #999',
            'email' => 'deleted_existing@anon.esagip.local',
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
            'deleted_at' => now()->subDays(90),
            'anonymized_at' => now()->subDays(20),
        ]);

        // Rule 3: Sleeping volunteers (>12 months inactive archived & tokens revoked; recent & admins untouched).
        $sleepingLoggedIn = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'last_login_at' => now()->subMonths(13),
        ]);
        $sleepingLoggedIn->createToken('mobile');

        $sleepingNeverLoggedIn = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'last_login_at' => null,
        ]);
        DB::table('users')->where('id', $sleepingNeverLoggedIn->id)->update(['created_at' => now()->subMonths(14)]);

        $recentVolunteer = $this->createVolunteerWithProfile([
            'status' => User::STATUS_APPROVED,
            'last_login_at' => now()->subMonths(6),
        ]);

        $inactiveAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'last_login_at' => now()->subMonths(18),
        ]);

        // Rule 4: Operations (>90 days completed/ended/cancelled archived; recent/ongoing untouched).
        $oldCompleted = $this->createOperation('Old Completed', Operation::STATUS_COMPLETED, now()->subDays(95), now()->subDays(92));
        $oldNaturallyEnded = $this->createOperation('Old Naturally Ended', Operation::STATUS_SCHEDULED, now()->subDays(95), now()->subDays(91));
        $oldCancelled = $this->createOperation('Old Cancelled', Operation::STATUS_CANCELLED, now()->subDays(100), now()->subDays(99));
        DB::table('operations')->where('id', $oldCancelled->id)->update(['updated_at' => now()->subDays(95)]);

        $recentCompleted = $this->createOperation('Recent Completed', Operation::STATUS_COMPLETED, now()->subDays(40), now()->subDays(30));
        $ongoingOp = $this->createOperation('Ongoing Op', Operation::STATUS_SCHEDULED, now()->subHour(), now()->addHours(4));

        // Attach historical attendance to expired soft-deleted volunteer to confirm preservation.
        $signup = Signup::create([
            'operation_id' => $oldCompleted->id,
            'user_id' => $deletedExpired->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(96),
        ]);
        $attendance = Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => now()->subDays(95),
            'checkout_at' => now()->subDays(95)->addHours(3),
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        // Rule 5: Activity logs (>2 years deleted; newer logs retained).
        $expiredLog = ActivityLog::create([
            'action' => 'login',
            'module' => 'auth',
            'details' => 'Two-year-old log',
            'created_at' => now()->subYears(2)->subDay(),
        ]);
        $recentLog = ActivityLog::create([
            'action' => 'login',
            'module' => 'auth',
            'details' => 'Recent log',
            'created_at' => now()->subYear(),
        ]);

        $this->artisan('esagip:purge-expired-data')
            ->expectsOutputToContain('Expired valid IDs purged (>30 days): 0')
            ->expectsOutputToContain('Soft-deleted volunteers archived (>60 days): 1')
            ->expectsOutputToContain('Inactive volunteers archived (>12 months): 2')
            ->expectsOutputToContain('Completed/cancelled operations archived (>90 days): 3')
            ->expectsOutputToContain('Activity logs deleted (>2 years): 1')
            ->assertSuccessful();

        // Verify Rule 1: Archive-only policy retains encrypted IDs.
        $this->assertNotNull($approvedOld->fresh()->volunteerProfile->id_document_data);
        $this->assertNotNull($rejectedOld->fresh()->volunteerProfile->id_document_data);
        $this->assertNotNull($pendingOld->fresh()->volunteerProfile->id_document_data);
        $this->assertNotNull($approvedRecent->fresh()->volunteerProfile->id_document_data);

        // Verify Rule 2: Soft-deleted volunteers (>60 days) are archived, never anonymized/wiped.
        $freshExpired = $deletedExpired->fresh();
        $this->assertNull($freshExpired->anonymized_at);
        $this->assertNotNull($freshExpired->archived_at);
        $this->assertSame('deactivated_60d', $freshExpired->archive_reason);
        $this->assertSame('Purge Candidate', $freshExpired->name);
        $this->assertNotNull($freshExpired->volunteerProfile);
        $this->assertCount(1, $freshExpired->skills);
        $this->assertDatabaseHas('attendance', ['id' => $attendance->id]);
        $this->assertNull($deletedWithinWindow->fresh()->archived_at);
        $this->assertSame('deleted_existing@anon.esagip.local', $alreadyAnonymized->fresh()->email);

        // Verify Rule 3
        $this->assertNotNull($sleepingLoggedIn->fresh()->archived_at);
        $this->assertSame('inactivity_12m', $sleepingLoggedIn->fresh()->archive_reason);
        $this->assertFalse($sleepingLoggedIn->fresh()->is_active);
        $this->assertCount(0, $sleepingLoggedIn->fresh()->tokens);

        $this->assertNotNull($sleepingNeverLoggedIn->fresh()->archived_at);
        $this->assertNull($recentVolunteer->fresh()->archived_at);
        $this->assertNull($inactiveAdmin->fresh()->archived_at);
        $this->assertTrue($inactiveAdmin->fresh()->is_active);

        // Verify Rule 4
        $this->assertNotNull($oldCompleted->fresh()->archived_at);
        $this->assertNull($oldCompleted->fresh()->archived_by);
        $this->assertNotNull($oldNaturallyEnded->fresh()->archived_at);
        $this->assertNotNull($oldCancelled->fresh()->archived_at);
        $this->assertNull($recentCompleted->fresh()->archived_at);
        $this->assertNull($ongoingOp->fresh()->archived_at);

        // Verify Rule 5 + zero-PII audit summary
        $this->assertDatabaseMissing('activity_logs', ['id' => $expiredLog->id]);
        $this->assertDatabaseHas('activity_logs', ['id' => $recentLog->id]);

        $summaryLog = ActivityLog::query()->where('action', 'data_retention_purge')->first();
        $this->assertNotNull($summaryLog);
        $this->assertNull($summaryLog->user_id);
        $this->assertNull($summaryLog->ip_address);
        $this->assertSame('System', $summaryLog->module);
        $this->assertStringContainsString('id_documents=0', (string) $summaryLog->details);
        $this->assertStringNotContainsString('purge.candidate@example.com', (string) $summaryLog->details);
        $this->assertStringNotContainsString('Purge Candidate', (string) $summaryLog->details);

        // Second run is idempotent with 0 records touched.
        $this->artisan('esagip:purge-expired-data')
            ->expectsOutputToContain('Expired valid IDs purged (>30 days): 0')
            ->expectsOutputToContain('Soft-deleted volunteers archived (>60 days): 0')
            ->expectsOutputToContain('Inactive volunteers archived (>12 months): 0')
            ->expectsOutputToContain('Completed/cancelled operations archived (>90 days): 0')
            ->expectsOutputToContain('Activity logs deleted (>2 years): 0')
            ->assertSuccessful();
    }

    public function test_purge_command_is_scheduled_daily_at_two_am_manila_time(): void
    {
        $events = app(Schedule::class)->events();

        $matchingEvent = collect($events)->first(
            fn ($event) => str_contains((string) $event->command, 'esagip:purge-expired-data'),
        );

        $this->assertNotNull($matchingEvent);
        $this->assertSame('0 2 * * *', $matchingEvent->expression);
        $this->assertSame('Asia/Manila', $matchingEvent->timezone);
    }

    private function createVolunteerWithProfile(array $userOverrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'password' => 'Password123',
        ], $userOverrides));

        $user->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'id_document_data' => base64_encode('fake-id-image'),
            'id_document_mime' => 'image/jpeg',
            'id_document_size' => 13,
            'id_document_uploaded_at' => now(),
        ]);

        return $user;
    }

    private function createOperation(string $title, string $status, Carbon $startsAt, Carbon $endsAt): Operation
    {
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
