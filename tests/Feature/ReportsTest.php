<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Attendance;
use App\Models\Operation;
use App\Models\Signup;
use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-01T02:00:00Z'));
    }

    public function test_operations_report_returns_fill_rate_and_display_status(): void
    {
        $admin = $this->createAdminWithReportsPermission();
        $futureOperation = $this->createOperation(
            'Future Operation',
            'Santolan Hall',
            Carbon::now('UTC')->addDays(2),
            Carbon::now('UTC')->addDays(2)->addHours(4),
            4,
        );
        $ongoingOperation = $this->createOperation(
            'Ongoing Operation',
            'Santolan Gym',
            Carbon::now('UTC')->subHour(),
            Carbon::now('UTC')->addHours(3),
            3,
        );
        $cancelledOperation = $this->createOperation(
            'Cancelled Operation',
            'Santolan Park',
            Carbon::now('UTC')->addDay(),
            Carbon::now('UTC')->addDay()->addHours(4),
            5,
            Operation::STATUS_CANCELLED,
        );

        $this->createSignup($futureOperation, $this->createVolunteer());
        $this->createSignup($futureOperation, $this->createVolunteer());
        $this->createSignup($ongoingOperation, $this->createVolunteer());

        $response = $this->actingAs($admin)->getJson('/api/admin/reports/operations')->assertOk();

        $response->assertJsonPath('message', 'OK')
            ->assertJsonPath('data.0.id', $futureOperation->id)
            ->assertJsonPath('data.0.status', Operation::STATUS_SCHEDULED)
            ->assertJsonPath('data.0.display_status', Operation::STATUS_SCHEDULED)
            ->assertJsonPath('data.0.signed_up', 2)
            ->assertJsonPath('data.0.capacity', 4)
            ->assertJsonPath('data.0.fill_rate', 50)
            ->assertJsonPath('data.1.id', $cancelledOperation->id)
            ->assertJsonPath('data.1.status', Operation::STATUS_CANCELLED)
            ->assertJsonPath('data.2.id', $ongoingOperation->id)
            ->assertJsonPath('data.2.display_status', Operation::DISPLAY_ONGOING)
            ->assertJsonPath('data.2.fill_rate', 33.3)
            ->assertJsonCount(3, 'data');
    }

    public function test_roster_csv_is_sanitized_and_logs_the_export(): void
    {
        $admin = $this->createAdminWithReportsPermission();
        $volunteer = $this->createVolunteer([
            'name' => '=SUM(1,1)',
            'email' => '+formula@example.test',
        ]);
        VolunteerProfile::create([
            'user_id' => $volunteer->id,
            'contact_number' => '-123456789',
            'address_area' => '@Santolan',
            'birthdate' => '1990-01-01',
            'is_resident' => true,
            'availability' => 'available',
            'training' => 'Ñ First Aid',
        ]);
        $volunteer->skills()->attach([
            Skill::create(['name' => 'First Aid', 'category' => 'Medical'])->id,
            Skill::create(['name' => 'Relief Packing', 'category' => 'Relief'])->id,
        ]);
        $this->createVolunteer(['status' => User::STATUS_PENDING]);
        $this->createVolunteer(['is_active' => false]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.31'])
            ->actingAs($admin)
            ->get('/api/admin/reports/roster.csv')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $response->assertHeader('Content-Disposition', 'attachment; filename="volunteer-roster.csv"');

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = $this->parseCsv(substr($csv, 3));
        $this->assertSame([
            'name',
            'email',
            'contact_number',
            'address_area',
            'availability',
            'skills',
            'training',
        ], $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame("'=SUM(1,1)", $rows[1][0]);
        $this->assertSame("'+formula@example.test", $rows[1][1]);
        $this->assertSame("'-123456789", $rows[1][2]);
        $this->assertSame("'@Santolan", $rows[1][3]);
        $this->assertSame('First Aid; Relief Packing', $rows[1][5]);
        $this->assertSame('Ñ First Aid', $rows[1][6]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'report_exported',
            'module' => 'Reports',
            'details' => 'Exported volunteer roster CSV.',
            'ip_address' => '203.0.113.31',
        ]);
    }

    public function test_operations_csv_includes_manila_time_confirmed_attendance_and_sanitized_cells(): void
    {
        $admin = $this->createAdminWithReportsPermission();
        $now = Carbon::now('UTC');
        $futureOperation = $this->createOperation(
            '-Future Operation',
            '@Santolan Hall',
            $now->copy()->addDays(2),
            $now->copy()->addDays(2)->addHours(4),
            3,
        );
        $ongoingOperation = $this->createOperation(
            '=Ongoing Operation',
            '+Relief Center',
            $now->copy()->subHour(),
            $now->copy()->addHours(3),
            2,
        );

        $futureSignup = $this->createSignup($futureOperation, $this->createVolunteer());
        Attendance::create([
            'signup_id' => $futureSignup->id,
            'status' => Attendance::STATUS_PENDING,
            'source' => Attendance::SOURCE_APP,
        ]);
        $ongoingSignup = $this->createSignup($ongoingOperation, $this->createVolunteer());
        Attendance::create([
            'signup_id' => $ongoingSignup->id,
            'status' => Attendance::STATUS_CONFIRMED,
            'source' => Attendance::SOURCE_APP,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.32'])
            ->actingAs($admin)
            ->get('/api/admin/reports/operations.csv')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $response->assertHeader('Content-Disposition', 'attachment; filename="operations-report.csv"');

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = $this->parseCsv(substr($csv, 3));
        $this->assertSame([
            'title',
            'location',
            'starts_at',
            'status',
            'slots',
            'signed_up',
            'confirmed_attendance',
            'fill_rate',
        ], $rows[0]);
        $this->assertSame(["'-Future Operation", "'@Santolan Hall"], array_slice($rows[1], 0, 2));
        $this->assertSame('2026-12-03T10:00:00+08:00', $rows[1][2]);
        $this->assertSame('scheduled', $rows[1][3]);
        $this->assertSame('0', $rows[1][6]);
        $this->assertSame('33.3%', $rows[1][7]);
        $this->assertSame(["'=Ongoing Operation", "'+Relief Center"], array_slice($rows[2], 0, 2));
        $this->assertSame('ongoing', $rows[2][3]);
        $this->assertSame('1', $rows[2][6]);
        $this->assertSame('50%', $rows[2][7]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'report_exported',
            'module' => 'Reports',
            'details' => 'Exported operations report CSV.',
            'ip_address' => '203.0.113.32',
        ]);
    }

    public function test_all_report_routes_require_authentication_and_reports_permission(): void
    {
        $routes = [
            '/api/admin/reports/operations',
            '/api/admin/reports/roster.csv',
            '/api/admin/reports/operations.csv',
        ];

        foreach ($routes as $route) {
            $this->getJson($route)
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Unauthenticated.');
        }

        $volunteer = $this->createVolunteer();
        foreach ($routes as $route) {
            $this->actingAs($volunteer)->getJson($route)->assertForbidden();
        }

        $disabledAdmin = $this->createAdminWithReportsPermission(isActive: false);
        foreach ($routes as $route) {
            $this->actingAs($disabledAdmin)->getJson($route)->assertForbidden();
        }

        $adminWithoutPermission = $this->createAdminWithReportsPermission(hasPermission: false);
        foreach ($routes as $route) {
            $this->actingAs($adminWithoutPermission)->getJson($route)->assertForbidden();
        }
    }

    public function test_superadmin_can_access_all_report_routes(): void
    {
        $superadmin = $this->createUser(User::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->getJson('/api/admin/reports/operations')
            ->assertOk();
        $this->get('/api/admin/reports/roster.csv')->assertOk();
        $this->get('/api/admin/reports/operations.csv')->assertOk();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function parseCsv(string $csv): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $csv, -1, PREG_SPLIT_NO_EMPTY);

        return array_map(static fn (string $line): array => str_getcsv($line), $lines);
    }

    private function createUser(
        string $role,
        string $status = User::STATUS_APPROVED,
        bool $isActive = true,
    ): User {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
            'is_active' => $isActive,
        ]);
    }

    private function createAdminWithReportsPermission(
        bool $hasPermission = true,
        bool $isActive = true,
    ): User {
        $admin = $this->createUser(User::ROLE_ADMIN, User::STATUS_APPROVED, $isActive);

        if ($hasPermission) {
            $admin->adminPermissions()->create([
                'permission' => AdminPermission::REPORTS_EXPORTS,
            ]);
        }

        return $admin;
    }

    private function createVolunteer(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
    }

    private function createOperation(
        string $title,
        string $location,
        Carbon $startsAt,
        Carbon $endsAt,
        int $volunteerSlots,
        string $status = Operation::STATUS_SCHEDULED,
    ): Operation {
        return Operation::create([
            'title' => $title,
            'description' => 'Report test operation.',
            'location' => $location,
            'starts_at' => $startsAt->copy()->utc(),
            'ends_at' => $endsAt->copy()->utc(),
            'volunteer_slots' => $volunteerSlots,
            'safety_reminder' => 'Follow the team lead instructions.',
            'safety_reminder_version' => '1.0',
            'status' => $status,
        ]);
    }

    private function createSignup(Operation $operation, User $volunteer): Signup
    {
        return $operation->signups()->create([
            'user_id' => $volunteer->id,
            'status' => Signup::STATUS_SIGNED_UP,
        ]);
    }
}
