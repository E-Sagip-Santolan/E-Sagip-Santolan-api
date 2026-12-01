<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AdminPermission;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-01T02:00:00Z'));
    }

    public function test_index_is_paginated_newest_first_and_includes_user_name(): void
    {
        $admin = $this->createAdminWithActivityLogsPermission();
        $actor = User::factory()->create(['name' => 'Maria Santos']);
        $start = Carbon::parse('2026-11-30T00:00:00Z');

        for ($index = 0; $index < 24; $index++) {
            $this->createLog(
                $actor,
                'action-'.$index,
                'Operations',
                'Details '.$index,
                $start->copy()->addMinutes($index),
            );
        }

        $this->createLog(
            null,
            'orphan-entry',
            'Auth',
            null,
            $start->copy()->subMinute(),
        );

        $firstPage = $this->actingAs($admin)
            ->getJson('/api/admin/activity-logs')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'user_id',
                    'user_name',
                    'action',
                    'module',
                    'details',
                    'ip_address',
                    'created_at',
                ]],
                'meta' => ['page', 'per_page', 'total', 'last_page'],
                'message',
            ])
            ->assertJsonPath('data.0.action', 'action-23')
            ->assertJsonPath('data.0.user_name', 'Maria Santos')
            ->assertJsonPath('data.0.created_at', '2026-11-30T08:23:00+08:00')
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.last_page', 2);

        $this->assertCount(20, $firstPage->json('data'));

        $secondPage = $this->getJson('/api/admin/activity-logs?page=2')
            ->assertOk()
            ->assertJsonPath('data.4.action', 'orphan-entry')
            ->assertJsonPath('data.4.user_id', null)
            ->assertJsonPath('data.4.user_name', null)
            ->assertJsonPath('meta.page', 2);

        $this->assertCount(5, $secondPage->json('data'));
    }

    public function test_index_filters_module_search_and_year(): void
    {
        $admin = $this->createAdminWithActivityLogsPermission();
        $actor = User::factory()->create();
        $matchingAction = $this->createLog(
            $actor,
            'Needle in action',
            'Reports',
            'Export completed.',
            Carbon::parse('2026-06-01T12:00:00Z'),
        );
        $matchingDetails = $this->createLog(
            $actor,
            'Other action',
            'reports',
            'Found the NEEDLE in details.',
            Carbon::parse('2026-06-02T12:00:00Z'),
        );
        $this->createLog(
            $actor,
            'Needle in action',
            'Operations',
            'Should not match module.',
            Carbon::parse('2026-06-03T12:00:00Z'),
        );
        $this->createLog(
            $actor,
            'Needle in action',
            'Reports',
            'Wrong year.',
            Carbon::parse('2025-06-03T12:00:00Z'),
        );

        $this->actingAs($admin)
            ->getJson('/api/admin/activity-logs?module=%20RePoRtS%20&search=needle&year=2026')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $matchingDetails->id)
            ->assertJsonPath('data.1.id', $matchingAction->id);
    }

    public function test_index_treats_date_filters_as_inclusive_manila_calendar_days(): void
    {
        $admin = $this->createAdminWithActivityLogsPermission();
        $actor = User::factory()->create();
        $atStart = $this->createLog(
            $actor,
            'at-start',
            'Operations',
            null,
            Carbon::parse('2026-11-29T16:00:00Z'),
        );
        $atEnd = $this->createLog(
            $actor,
            'at-end',
            'Operations',
            null,
            Carbon::parse('2026-11-30T15:59:59Z'),
        );
        $this->createLog(
            $actor,
            'next-day',
            'Operations',
            null,
            Carbon::parse('2026-11-30T16:00:00Z'),
        );
        $this->createLog(
            $actor,
            'previous-day',
            'Operations',
            null,
            Carbon::parse('2026-11-29T15:59:59Z'),
        );

        $this->actingAs($admin)
            ->getJson('/api/admin/activity-logs?date_from=2026-11-30&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $atEnd->id)
            ->assertJsonPath('data.1.id', $atStart->id);
    }

    public function test_export_csv_applies_filters_and_logs_after_export_snapshot(): void
    {
        $admin = $this->createAdminWithActivityLogsPermission();
        $formulaUser = User::factory()->create(['name' => '=Formula User']);
        $this->createLog(
            $formulaUser,
            '+action',
            '-Custom',
            '@detail',
            Carbon::parse('2026-11-30T10:00:00+08:00'),
            '=192.0.2.1',
        );
        $this->createLog(
            $formulaUser,
            'other action',
            'Other',
            '@detail',
            Carbon::parse('2026-11-30T11:00:00+08:00'),
        );

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.44'])
            ->actingAs($admin)
            ->get('/api/admin/activity-logs.csv?'.http_build_query([
                'module' => ' -CUSTOM ',
                'search' => '@DETAIL',
                'date_from' => '2026-11-30',
                'date_to' => '2026-11-30',
                'page' => 99,
            ]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="activity-logs.csv"');

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = $this->parseCsv(substr($csv, 3));
        $this->assertSame([
            'created_at',
            'user_name',
            'action',
            'module',
            'details',
            'ip_address',
        ], $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame('2026-11-30T10:00:00+08:00', $rows[1][0]);
        $this->assertSame("'=Formula User", $rows[1][1]);
        $this->assertSame("'+action", $rows[1][2]);
        $this->assertSame("'-Custom", $rows[1][3]);
        $this->assertSame("'@detail", $rows[1][4]);
        $this->assertSame("'=192.0.2.1", $rows[1][5]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'report_exported',
            'module' => 'Reports',
            'details' => 'Exported activity logs CSV.',
            'ip_address' => '203.0.113.44',
        ]);
        $this->assertNotContains(
            'Exported activity logs CSV.',
            array_column(array_slice($rows, 1), 4),
        );
    }

    public function test_invalid_date_filters_year_and_page_return_422(): void
    {
        $admin = $this->createAdminWithActivityLogsPermission();

        $this->actingAs($admin)
            ->getJson('/api/admin/activity-logs?date_from=2026-13-40&date_to=not-a-date&year=26&page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from', 'date_to', 'year', 'page']);

        $this->getJson('/api/admin/activity-logs?date_from=2026-12-02&date_to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        $this->getJson('/api/admin/activity-logs.csv?year=26')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['year']);
    }

    public function test_activity_log_routes_require_authentication_and_activity_logs_permission(): void
    {
        $routes = [
            '/api/admin/activity-logs',
            '/api/admin/activity-logs.csv',
        ];

        foreach ($routes as $route) {
            $this->getJson($route)
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Unauthenticated.');
        }

        $volunteer = $this->createUser(User::ROLE_VOLUNTEER);
        foreach ($routes as $route) {
            $this->actingAs($volunteer)->getJson($route)->assertForbidden();
        }

        $disabledAdmin = $this->createAdminWithActivityLogsPermission(isActive: false);
        foreach ($routes as $route) {
            $this->actingAs($disabledAdmin)->getJson($route)->assertForbidden();
        }

        $adminWithOtherPermission = $this->createAdminWithPermission(AdminPermission::REPORTS_EXPORTS);
        foreach ($routes as $route) {
            $this->actingAs($adminWithOtherPermission)->getJson($route)->assertForbidden();
        }
    }

    public function test_superadmin_can_access_both_activity_log_routes(): void
    {
        $superadmin = $this->createUser(User::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)->getJson('/api/admin/activity-logs')->assertOk();
        $this->get('/api/admin/activity-logs.csv')->assertOk();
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

    private function createLog(
        ?User $user,
        string $action,
        string $module,
        ?string $details,
        Carbon $createdAt,
        ?string $ipAddress = '192.0.2.10',
    ): ActivityLog {
        return ActivityLog::create([
            'user_id' => $user?->id,
            'action' => $action,
            'module' => $module,
            'details' => $details,
            'ip_address' => $ipAddress,
            'created_at' => $createdAt->copy()->utc(),
        ]);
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

    private function createAdminWithActivityLogsPermission(bool $isActive = true): User
    {
        return $this->createAdminWithPermission(AdminPermission::ACTIVITY_LOGS, $isActive);
    }

    private function createAdminWithPermission(string $permission, bool $isActive = true): User
    {
        $admin = $this->createUser(User::ROLE_ADMIN, User::STATUS_APPROVED, $isActive);
        $admin->adminPermissions()->create(['permission' => $permission]);

        return $admin;
    }
}
