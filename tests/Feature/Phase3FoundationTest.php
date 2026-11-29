<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\SafetyAcknowledgment;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Database\Seeders\OperationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase3FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase3_tables_and_required_operation_columns_exist(): void
    {
        foreach (['operations', 'operation_skills', 'signups', 'safety_acknowledgments'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }

        $this->assertTrue(Schema::hasColumns('operations', [
            'ends_at',
            'safety_reminder',
            'safety_reminder_version',
        ]));

        $operationColumns = collect(Schema::getColumns('operations'))->keyBy('name');
        $this->assertFalse($operationColumns['ends_at']['nullable']);
        $this->assertFalse($operationColumns['safety_reminder']['nullable']);

        $operationIndexes = array_column(Schema::getIndexes('operations'), 'columns');
        foreach ([['status'], ['starts_at'], ['ends_at'], ['status', 'starts_at', 'ends_at']] as $columns) {
            $this->assertContains($columns, $operationIndexes);
        }

        $this->assertContains(
            ['skill_id'],
            array_column(Schema::getIndexes('operation_skills'), 'columns'),
        );
        $signupIndexes = array_column(Schema::getIndexes('signups'), 'columns');
        $this->assertContains(['status'], $signupIndexes);
        $this->assertContains(['user_id', 'status'], $signupIndexes);
    }

    public function test_additive_migration_backfills_existing_operations_before_enforcing_required_fields(): void
    {
        $migration = require database_path(
            'migrations/2026_11_29_100005_add_phase3_operation_fields_and_indexes.php',
        );
        $migration->down();

        DB::table('operations')->insert([
            'title' => 'Legacy Operation',
            'description' => 'Created before the Phase 3 fields were added.',
            'location' => 'Santolan',
            'starts_at' => '2026-12-01 10:00:00',
            'volunteer_slots' => 10,
            'status' => Operation::STATUS_SCHEDULED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration->up();

        $this->assertDatabaseHas('operations', [
            'title' => 'Legacy Operation',
            'ends_at' => '2026-12-01 14:00:00',
            'safety_reminder' => 'Wear closed-toe shoes, follow BDRRMC safety protocols, and report to the team lead.',
            'safety_reminder_version' => '1.0',
        ]);
    }

    public function test_operation_display_status_and_visibility_follow_its_schedule(): void
    {
        $startsAt = Carbon::parse('2026-12-01 10:00:00');
        $endsAt = $startsAt->copy()->addHours(4);
        $operation = new Operation([
            'status' => Operation::STATUS_SCHEDULED,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);

        Carbon::setTestNow($startsAt->copy()->subMinute());
        $this->assertSame(Operation::STATUS_SCHEDULED, $operation->displayStatus());
        $this->assertTrue($operation->isVisibleToVolunteers());

        Carbon::setTestNow($startsAt);
        $this->assertSame(Operation::DISPLAY_ONGOING, $operation->displayStatus());

        Carbon::setTestNow($endsAt);
        $this->assertSame(Operation::STATUS_COMPLETED, $operation->displayStatus());
        $this->assertFalse($operation->isVisibleToVolunteers());

        $operation->status = Operation::STATUS_CANCELLED;
        $this->assertSame(Operation::STATUS_CANCELLED, $operation->displayStatus());

        Carbon::setTestNow();
    }

    public function test_attendance_model_relations_and_hours_follow_review_status_and_timestamps(): void
    {
        $operation = $this->createOperation();
        $volunteer = $this->createVolunteer();
        $reviewer = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
        ]);
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        $attendance = Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => Carbon::parse('2026-12-01 08:00:00'),
            'checkout_at' => Carbon::parse('2026-12-01 12:30:00'),
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
            'confirmed_by' => $reviewer->id,
            'confirmed_at' => now(),
        ]);

        $this->assertSame('attendance', $attendance->getTable());
        $this->assertSame($signup->id, $attendance->signup->id);
        $this->assertSame($volunteer->id, $attendance->volunteer->id);
        $this->assertSame($operation->id, $attendance->operation->id);
        $this->assertSame($reviewer->id, $attendance->confirmedBy->id);
        $this->assertSame($attendance->id, $signup->attendance->id);
        $this->assertSame($attendance->id, $operation->attendance->first()->id);
        $this->assertSame(0.0, $attendance->hours());

        $attendance->status = Attendance::STATUS_CONFIRMED;
        $this->assertSame(4.5, $attendance->hours());

        $attendance->checkout_at = Carbon::parse('2026-12-01 07:59:59');
        $this->assertSame(0.0, $attendance->hours());

        $attendance->checkout_at = null;
        $this->assertSame(0.0, $attendance->hours());

        $attendance->checkout_at = Carbon::parse('2026-12-01 12:30:00');
        $attendance->checkin_at = null;
        $this->assertSame(0.0, $attendance->hours());
    }

    public function test_operation_checkin_code_generator_returns_six_numeric_digits(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', Operation::generateCheckinCode());
    }

    public function test_safety_reminder_version_increments_its_minor_number(): void
    {
        $operation = new Operation([
            'safety_reminder_version' => '1.0',
        ]);

        $this->assertSame('1.1', $operation->bumpSafetyReminderVersion());
        $this->assertSame('1.2', $operation->bumpSafetyReminderVersion());
    }

    public function test_operation_availability_tracks_active_scheduled_signups(): void
    {
        $volunteer = $this->createVolunteer();
        $volunteer->volunteerProfile()->create([
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_UNAVAILABLE,
        ]);

        $operation = $this->createOperation();
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        $volunteer->syncOperationAvailability();
        $this->assertSame(
            VolunteerProfile::AVAILABILITY_ON_OPERATION,
            $volunteer->fresh()->volunteerProfile->availability,
        );

        $signup->update(['status' => Signup::STATUS_CANCELLED]);
        $volunteer->syncOperationAvailability();

        $this->assertSame(
            VolunteerProfile::AVAILABILITY_AVAILABLE,
            $volunteer->fresh()->volunteerProfile->availability,
        );
    }

    public function test_signup_unique_constraint_is_enforced(): void
    {
        $volunteer = $this->createVolunteer();
        $operation = $this->createOperation();
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
    }

    public function test_safety_acknowledgment_is_unique_per_signup(): void
    {
        $signup = $this->createOperation()->signups()->create([
            'user_id' => $this->createVolunteer()->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);

        SafetyAcknowledgment::create([
            'signup_id' => $signup->id,
            'reminder_version' => '1.0',
            'acknowledged_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        SafetyAcknowledgment::create([
            'signup_id' => $signup->id,
            'reminder_version' => '1.0',
            'acknowledged_at' => now(),
        ]);
    }

    public function test_operation_and_user_foreign_keys_cascade_to_related_records(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $operation = $this->createOperation();
        $operation->skills()->attach($skill);

        $volunteer = $this->createVolunteer();
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        SafetyAcknowledgment::create([
            'signup_id' => $signup->id,
            'reminder_version' => '1.0',
            'acknowledged_at' => now(),
        ]);

        $operation->delete();

        $this->assertDatabaseMissing('operation_skills', [
            'operation_id' => $operation->id,
            'skill_id' => $skill->id,
        ]);
        $this->assertDatabaseMissing('signups', ['id' => $signup->id]);
        $this->assertDatabaseMissing('safety_acknowledgments', ['signup_id' => $signup->id]);
    }

    public function test_skill_and_user_foreign_keys_cascade_and_creator_deletion_sets_null(): void
    {
        $creator = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
        ]);
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $operation = $this->createOperation(['created_by' => $creator->id]);
        $operation->skills()->attach($skill);

        $volunteer = $this->createVolunteer();
        $signup = $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now(),
        ]);
        SafetyAcknowledgment::create([
            'signup_id' => $signup->id,
            'reminder_version' => '1.0',
            'acknowledged_at' => now(),
        ]);

        $skill->delete();
        $this->assertDatabaseMissing('operation_skills', [
            'operation_id' => $operation->id,
            'skill_id' => $skill->id,
        ]);

        $volunteer->delete();
        $this->assertDatabaseMissing('signups', ['id' => $signup->id]);
        $this->assertDatabaseMissing('safety_acknowledgments', ['signup_id' => $signup->id]);

        $creator->delete();
        $this->assertDatabaseHas('operations', [
            'id' => $operation->id,
            'created_by' => null,
        ]);
    }

    public function test_operation_skill_composite_key_is_unique(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $operation = $this->createOperation();
        $operation->skills()->attach($skill);

        $this->expectException(QueryException::class);

        $operation->skills()->attach($skill);
    }

    public function test_operation_seeder_is_idempotent_and_links_seeded_skills(): void
    {
        app(OperationSeeder::class)->run();
        app(OperationSeeder::class)->run();

        $this->assertDatabaseCount('operations', 2);
        $this->assertDatabaseHas('operations', [
            'title' => 'Flood Clean-Up',
            'safety_reminder_version' => '1.0',
        ]);
        $this->assertDatabaseHas('operations', [
            'title' => 'Relief Packing',
            'safety_reminder_version' => '1.0',
        ]);

        $this->assertSame(2, Operation::query()->where('title', 'Flood Clean-Up')->firstOrFail()->skills()->count());
        $this->assertSame(2, Operation::query()->where('title', 'Relief Packing')->firstOrFail()->skills()->count());
    }

    public function test_approved_volunteer_middleware_restricts_access(): void
    {
        Route::middleware(['auth:sanctum', 'approved_volunteer'])
            ->get('/api/test-approved-volunteer', fn () => response()->json(['message' => 'OK']));

        $this->getJson('/api/test-approved-volunteer')->assertUnauthorized();

        $pendingVolunteer = $this->createVolunteer(['status' => User::STATUS_PENDING]);
        $this->actingAs($pendingVolunteer)->getJson('/api/test-approved-volunteer')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have access to this action.');

        $rejectedVolunteer = $this->createVolunteer(['status' => User::STATUS_REJECTED]);
        $this->actingAs($rejectedVolunteer)->getJson('/api/test-approved-volunteer')->assertForbidden();

        $approvedVolunteer = $this->createVolunteer(['status' => User::STATUS_APPROVED]);
        $this->actingAs($approvedVolunteer)->getJson('/api/test-approved-volunteer')
            ->assertOk()
            ->assertJsonPath('message', 'OK');

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->actingAs($admin)->getJson('/api/test-approved-volunteer')->assertForbidden();

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->actingAs($superadmin)->getJson('/api/test-approved-volunteer')->assertForbidden();

        $disabledVolunteer = $this->createVolunteer([
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
        ]);
        $this->actingAs($disabledVolunteer)->getJson('/api/test-approved-volunteer')->assertForbidden();
    }

    public function test_operations_view_middleware_allows_only_authorized_active_users(): void
    {
        Route::middleware(['auth:sanctum', 'operations.view'])
            ->get('/api/test-operations-view', fn () => response()->json(['message' => 'OK']));

        $this->getJson('/api/test-operations-view')->assertUnauthorized();

        $approvedVolunteer = $this->createVolunteer(['status' => User::STATUS_APPROVED]);
        $this->actingAs($approvedVolunteer)->getJson('/api/test-operations-view')->assertOk();

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);
        $this->actingAs($admin)->getJson('/api/test-operations-view')->assertOk();

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->actingAs($superadmin)->getJson('/api/test-operations-view')->assertOk();

        $unauthorizedAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->actingAs($unauthorizedAdmin)->getJson('/api/test-operations-view')->assertForbidden();

        $pendingVolunteer = $this->createVolunteer(['status' => User::STATUS_PENDING]);
        $this->actingAs($pendingVolunteer)->getJson('/api/test-operations-view')->assertForbidden();

        $rejectedVolunteer = $this->createVolunteer(['status' => User::STATUS_REJECTED]);
        $this->actingAs($rejectedVolunteer)->getJson('/api/test-operations-view')->assertForbidden();

        $disabledSuperadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => false,
        ]);
        $this->actingAs($disabledSuperadmin)->getJson('/api/test-operations-view')->assertForbidden();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createOperation(array $attributes = []): Operation
    {
        return Operation::create(array_merge([
            'title' => 'Test Operation',
            'description' => 'A test operation.',
            'location' => 'Santolan',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_SCHEDULED,
        ], $attributes));
    }

    private function createVolunteer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
    }
}
