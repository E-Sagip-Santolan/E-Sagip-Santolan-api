<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AdminPermission;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_log_model_has_no_updated_at_and_logger_records_entry(): void
    {
        $this->assertNull(ActivityLog::UPDATED_AT);

        $user = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
        ]);

        $entry = ActivityLogger::log($user, 'custom_action', 'auth', 'Sample log entry.');

        $this->assertDatabaseHas('activity_logs', [
            'id' => $entry->id,
            'user_id' => $user->id,
            'action' => 'custom_action',
            'module' => 'auth',
            'details' => 'Sample log entry.',
            'ip_address' => '127.0.0.1',
        ]);
        $this->assertNotNull($entry->created_at);

        $guestEntry = ActivityLogger::log(null, 'guest_action', 'auth', 'No user attached.');
        $this->assertNull($guestEntry->user_id);
    }

    public function test_trusted_proxy_header_stores_real_visitor_ip_on_sign_in(): void
    {
        $volunteer = User::factory()->create([
            'email' => 'juan@example.test',
            'password' => 'Password123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->withHeaders([
            'X-Forwarded-For' => '203.0.113.45',
        ])->postJson('/api/login', [
            'email' => 'juan@example.test',
            'password' => 'Password123',
        ])->assertStatus(200);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'login',
            'module' => 'auth',
            'ip_address' => '203.0.113.45',
        ]);
    }

    public function test_failed_admin_sign_in_logs_typed_email_without_password(): void
    {
        User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'SecretPass123',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->withHeaders([
            'X-Forwarded-For' => '198.51.100.10',
        ])->postJson('/api/admin/login', [
            'email' => 'Admin@Example.test',
            'password' => 'WrongPass999',
        ])->assertStatus(401);

        $log = ActivityLog::where('action', 'admin_login_failed')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertNull($log->user_id);
        $this->assertSame('auth', $log->module);
        $this->assertSame('198.51.100.10', $log->ip_address);
        $this->assertStringContainsString('admin@example.test', $log->details);
        $this->assertStringNotContainsString('WrongPass999', $log->details);
    }

    public function test_volunteer_attempting_admin_sign_in_logs_failed_admin_login(): void
    {
        $volunteer = User::factory()->create([
            'email' => 'volunteer@example.test',
            'password' => 'Password123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->postJson('/api/admin/login', [
            'email' => 'volunteer@example.test',
            'password' => 'Password123',
        ])->assertStatus(403);

        $log = ActivityLog::where('action', 'admin_login_failed')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertSame($volunteer->id, $log->user_id);
        $this->assertSame('auth', $log->module);
        $this->assertStringContainsString('volunteer@example.test', $log->details);
        $this->assertStringNotContainsString('Password123', $log->details);
    }

    public function test_admin_permission_change_and_deactivation_log_clear_details(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin = User::factory()->create([
            'email' => 'liza@example.test',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($superadmin);

        $this->putJson("/api/admins/{$admin->id}", [
            'permissions' => [AdminPermission::VOLUNTEER_APPROVALS],
            'current_password' => 'password',
        ])->assertStatus(200);

        $permLog = ActivityLog::where('action', 'admin_updated')->latest('id')->first();
        $this->assertNotNull($permLog);
        $this->assertSame('admins', $permLog->module);
        $this->assertStringContainsString('permissions updated', $permLog->details);

        $this->putJson("/api/admins/{$admin->id}", [
            'is_active' => false,
        ])->assertStatus(200);

        $deactivateLog = ActivityLog::where('action', 'admin_updated')->latest('id')->first();
        $this->assertNotNull($deactivateLog);
        $this->assertSame('admins', $deactivateLog->module);
        $this->assertStringContainsString('deactivated', $deactivateLog->details);
    }
}
