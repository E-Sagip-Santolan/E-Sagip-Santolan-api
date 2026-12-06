<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Version12SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_version_1_2_columns_and_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'last_login_at',
            'archived_at',
            'archive_reason',
            'deleted_at',
            'deletion_requested_at',
            'anonymized_at',
        ]));

        $this->assertTrue(Schema::hasColumns('operations', [
            'archived_at',
            'archived_by',
        ]));

        $this->assertTrue(Schema::hasColumns('attendance', [
            'recorded_offline',
            'client_recorded_at',
            'client_checkout_at',
            'synced_at',
        ]));

        $this->assertTrue(Schema::hasIndex('users', ['last_login_at']));
        $this->assertTrue(Schema::hasIndex('users', ['archived_at']));
        $this->assertTrue(Schema::hasIndex('users', ['deleted_at']));
        $this->assertTrue(Schema::hasIndex('operations', ['archived_at']));
    }

    public function test_operations_archived_by_nullifies_on_user_delete_and_attendance_defaults_recorded_offline_false(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
        ]);
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
        ]);

        $operation = Operation::create([
            'title' => 'Archived Cleanup',
            'location' => 'Santolan Covered Court',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->subDays(10)->addHours(4),
            'volunteer_slots' => 10,
            'safety_reminder' => 'Follow safety rules.',
            'safety_reminder_version' => '1.0',
            'status' => Operation::STATUS_COMPLETED,
            'created_by' => $admin->id,
        ]);

        DB::table('operations')->where('id', $operation->id)->update([
            'archived_at' => now(),
            'archived_by' => $admin->id,
        ]);

        $signup = Signup::create([
            'operation_id' => $operation->id,
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
            'created_at' => now()->subDays(11),
        ]);

        $attendance = Attendance::create([
            'signup_id' => $signup->id,
            'checkin_at' => now()->subDays(10),
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);

        $this->assertFalse((bool) $attendance->fresh()->recorded_offline);

        $admin->delete();

        $this->assertDatabaseHas('operations', [
            'id' => $operation->id,
            'archived_by' => null,
        ]);
    }
}
