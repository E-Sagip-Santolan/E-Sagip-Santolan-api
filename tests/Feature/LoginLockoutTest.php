<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginLockoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_five_failed_volunteer_logins_across_rotating_ips_lock_account_for_15_minutes(): void
    {
        $volunteer = User::factory()->create([
            'email' => 'juan@example.com',
            'password' => 'Password123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        // Rotate client IP on every attempt to bypass the per-IP rate limiter.
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/login', [
                    'email' => 'juan@example.com',
                    'password' => 'WrongPassword1',
                ])
                ->assertUnauthorized();
        }

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'login_locked',
            'module' => 'auth',
            'ip_address' => '203.0.113.5',
        ]);

        // Even with the correct password from a new IP, the account stays locked for 15 minutes.
        $lockedResponse = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/login', [
                'email' => 'JUAN@EXAMPLE.COM',
                'password' => 'Password123',
            ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed sign-in attempts. Please try again in 15 minute(s).');

        $this->assertGreaterThan(0, (int) $lockedResponse->headers->get('Retry-After'));

        // After 15 minutes pass, the lock clears and the valid password signs in.
        Carbon::setTestNow(now()->addMinutes(16));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/login', [
                'email' => 'juan@example.com',
                'password' => 'Password123',
            ])
            ->assertOk();
    }

    public function test_admin_login_shares_cross_ip_lockout_and_logs_lockout(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin.lock@example.com',
            'password' => 'AdminPass123',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        for ($i = 10; $i < 15; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->postJson('/api/admin/login', [
                    'email' => 'admin.lock@example.com',
                    'password' => 'WrongAdmin1',
                ])
                ->assertUnauthorized();
        }

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'login_locked',
            'module' => 'auth',
            'ip_address' => '198.51.100.14',
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->postJson('/api/admin/login', [
                'email' => 'admin.lock@example.com',
                'password' => 'AdminPass123',
            ])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_successful_login_resets_failure_counter_and_unknown_emails_lock_without_enumeration(): void
    {
        User::factory()->create([
            'email' => 'maria@example.com',
            'password' => 'Password123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        // 3 failures followed by a successful login resets the counter.
        for ($i = 1; $i <= 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/login', [
                    'email' => 'maria@example.com',
                    'password' => 'WrongPass1',
                ])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->postJson('/api/login', [
                'email' => 'maria@example.com',
                'password' => 'Password123',
            ])
            ->assertOk();

        // 3 more failures still return 401 instead of locking prematurely.
        for ($i = 21; $i <= 23; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/login', [
                    'email' => 'maria@example.com',
                    'password' => 'WrongPass1',
                ])
                ->assertUnauthorized();
        }

        // Unknown email also locks after 5 failures across IPs without revealing non-existence.
        for ($i = 30; $i < 35; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/login', [
                    'email' => 'ghost@example.com',
                    'password' => 'WrongPass1',
                ])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])
            ->postJson('/api/login', [
                'email' => 'ghost@example.com',
                'password' => 'WrongPass1',
            ])
            ->assertStatus(429);
    }

    public function test_lockout_reads_thresholds_from_auth_config_rather_than_env(): void
    {
        config([
            'auth.login_lockout.max_attempts' => 2,
            'auth.login_lockout.minutes' => 5,
        ]);

        User::factory()->create([
            'email' => 'config.lock@example.com',
            'password' => 'Password123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 2; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->postJson('/api/login', [
                    'email' => 'config.lock@example.com',
                    'password' => 'WrongPass1',
                ])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/login', [
                'email' => 'config.lock@example.com',
                'password' => 'Password123',
            ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed sign-in attempts. Please try again in 5 minute(s).');
    }
}
