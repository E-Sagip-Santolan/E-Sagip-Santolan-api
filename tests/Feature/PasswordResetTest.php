<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Models\PasswordResetCode;
use App\Models\User;
use App\Services\LoginLockout;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 15:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_forgot_password_prevents_enumeration_and_invalidates_prior_codes(): void
    {
        Mail::fake();

        $expectedPayload = [
            'data' => [
                'expires_in_minutes' => PasswordResetCode::EXPIRES_MINUTES,
            ],
            'message' => 'If an active account exists for that email, a 6-digit reset code has been sent.',
        ];

        // Validation failure (422)
        $this->postJson('/api/forgot-password', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        // Unknown email -> identical 200 response with zero emails sent
        $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertExactJson($expectedPayload);

        // Inactive, archived, and soft-deleted accounts -> identical 200 with zero emails sent
        User::factory()->create([
            'email' => 'inactive@example.com',
            'is_active' => false,
        ]);
        User::factory()->create([
            'email' => 'archived@example.com',
            'is_active' => false,
            'archived_at' => now()->subDay(),
        ]);
        User::factory()->create([
            'email' => 'deleted@example.com',
            'is_active' => false,
            'deleted_at' => now()->subDay(),
        ]);

        foreach (['inactive@example.com', 'archived@example.com', 'deleted@example.com'] as $blockedEmail) {
            $this->postJson('/api/forgot-password', ['email' => $blockedEmail])
                ->assertOk()
                ->assertExactJson($expectedPayload);
        }

        Mail::assertNothingSent();

        // Active account receives hashed 6-digit OTP; second request invalidates the first
        $volunteer = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->postJson('/api/forgot-password', ['email' => '  JUAN@EXAMPLE.COM '])
            ->assertOk()
            ->assertExactJson($expectedPayload);

        Mail::assertSent(PasswordResetCodeMail::class, 1);
        $firstMail = Mail::sent(PasswordResetCodeMail::class)->first();
        $firstCode = $firstMail->code;
        $this->assertTrue($firstMail->hasTo('juan@example.com'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $firstCode);

        $firstRecord = PasswordResetCode::query()->where('user_id', $volunteer->id)->firstOrFail();
        $this->assertNotSame($firstCode, $firstRecord->code_hash);
        $this->assertTrue(Hash::check($firstCode, $firstRecord->code_hash));
        $this->assertNull($firstRecord->used_at);

        $this->postJson('/api/forgot-password', ['email' => 'juan@example.com'])
            ->assertOk();

        Mail::assertSentCount(2);
        $secondCode = Mail::sent(PasswordResetCodeMail::class)->last()->code;

        $this->assertNotNull($firstRecord->fresh()->used_at);

        // First code must no longer work once replaced
        $this->postJson('/api/reset-password', [
            'email' => 'juan@example.com',
            'code' => $firstCode,
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // Second code works
        $this->postJson('/api/reset-password', [
            'email' => 'juan@example.com',
            'code' => $secondCode,
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertOk();
    }

    public function test_reset_password_updates_password_revokes_tokens_clears_lockout_and_logs_audit(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'pedro@example.com',
            'password' => 'OldPassword123',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'must_change_password' => true,
        ]);

        // Seed active tokens across devices and trigger login lockout
        $user->createToken('device-1');
        $user->createToken('device-2');
        $this->assertSame(2, $user->tokens()->count());

        /** @var LoginLockout $lockout */
        $lockout = app(LoginLockout::class);
        for ($i = 0; $i < 5; $i++) {
            $lockout->recordFailure($user->email);
        }
        $this->assertGreaterThan(0, $lockout->secondsRemaining($user->email));

        $this->postJson('/api/forgot-password', ['email' => 'pedro@example.com'])->assertOk();
        $code = Mail::sent(PasswordResetCodeMail::class)->last()->code;

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->postJson('/api/reset-password', [
                'email' => 'pedro@example.com',
                'code' => $code,
                'password' => 'NewPassword456',
                'password_confirmation' => 'NewPassword456',
            ])
            ->assertOk()
            ->assertExactJson([
                'data' => null,
                'message' => 'Password reset successfully. Please sign in with your new password.',
            ]);

        $fresh = $user->fresh();
        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(Hash::check('NewPassword456', $fresh->password));
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame(0, $lockout->secondsRemaining($user->email));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'action' => 'password_reset',
            'module' => 'auth',
            'ip_address' => '203.0.113.77',
        ]);

        // Reusing the same code fails
        $this->postJson('/api/reset-password', [
            'email' => 'pedro@example.com',
            'code' => $code,
            'password' => 'AnotherPass789',
            'password_confirmation' => 'AnotherPass789',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // Can now log in with new password
        $this->postJson('/api/login', [
            'email' => 'pedro@example.com',
            'password' => 'NewPassword456',
        ])->assertOk();
    }

    public function test_reset_password_enforces_validation_expiry_and_five_attempt_lockout(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'maria@example.com',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        // 422 on weak/unconfirmed password & bad code format
        $this->postJson('/api/reset-password', [
            'email' => 'maria@example.com',
            'code' => '123',
            'password' => 'short',
            'password_confirmation' => 'mismatch',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'password']);

        // 422 for unknown email
        $this->postJson('/api/reset-password', [
            'email' => 'unknown@example.com',
            'code' => '123456',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // Expired code (>15 minutes)
        $this->postJson('/api/forgot-password', ['email' => 'maria@example.com'])->assertOk();
        $expiredCode = Mail::sent(PasswordResetCodeMail::class)->last()->code;

        Carbon::setTestNow(now()->addMinutes(16));

        $this->postJson('/api/reset-password', [
            'email' => 'maria@example.com',
            'code' => $expiredCode,
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // Exhaust 5 wrong attempts; correct code must then fail
        Carbon::setTestNow(now()->addMinutes(2));

        $this->postJson('/api/forgot-password', ['email' => 'maria@example.com'])->assertOk();
        $activeCode = Mail::sent(PasswordResetCodeMail::class)->last()->code;
        $wrongCode = $activeCode === '000000' ? '999999' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/reset-password', [
                'email' => 'maria@example.com',
                'code' => $wrongCode,
                'password' => 'ValidPassword123',
                'password_confirmation' => 'ValidPassword123',
            ])->assertUnprocessable()
                ->assertJsonValidationErrors(['code']);
        }

        Carbon::setTestNow(now()->addMinutes(2));

        $this->postJson('/api/reset-password', [
            'email' => 'maria@example.com',
            'code' => $activeCode,
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }

    public function test_password_reset_endpoints_enforce_rate_limits(): void
    {
        Mail::fake();

        User::factory()->create([
            'email' => 'throttle@example.com',
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/forgot-password', ['email' => 'throttle@example.com'])->assertOk();
        }

        $this->postJson('/api/forgot-password', ['email' => 'throttle@example.com'])->assertStatus(429);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/reset-password', [
                'email' => 'throttle@example.com',
                'code' => '000000',
                'password' => 'ValidPassword123',
                'password_confirmation' => 'ValidPassword123',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/reset-password', [
            'email' => 'throttle@example.com',
            'code' => '000000',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ])->assertStatus(429);
    }
}
