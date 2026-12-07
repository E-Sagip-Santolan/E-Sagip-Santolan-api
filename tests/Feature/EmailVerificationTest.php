<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 14:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_send_requires_authentication_and_rejects_already_verified_user_with_409(): void
    {
        Mail::fake();

        $this->postJson('/api/me/email-verification/send')->assertUnauthorized();

        $verifiedUser = User::factory()->create([
            'email' => 'verified@example.com',
            'email_verified_at' => now()->subDay(),
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($verifiedUser);

        $this->postJson('/api/me/email-verification/send')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Email is already verified.');

        Mail::assertNothingSent();
    }

    public function test_user_can_request_and_verify_otp_code_while_invalidating_prior_codes(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'email_verified_at' => null,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_PENDING,
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/me/email-verification/send')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'email' => 'juan@example.com',
                    'expires_in_minutes' => EmailVerificationCode::EXPIRES_MINUTES,
                ],
                'message' => 'Verification code sent to your email.',
            ]);

        Mail::assertSent(EmailVerificationCodeMail::class, 1);
        $sent = Mail::sent(EmailVerificationCodeMail::class);
        $firstCode = $sent[0]->code;
        $this->assertTrue($sent[0]->hasTo($user->email));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $firstCode);

        $firstRecord = EmailVerificationCode::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertNotSame($firstCode, $firstRecord->code_hash);
        $this->assertTrue(Hash::check($firstCode, $firstRecord->code_hash));
        $this->assertNull($firstRecord->used_at);

        // Request a second code; the first one must be invalidated.
        $this->postJson('/api/me/email-verification/send')->assertOk();

        Mail::assertSentCount(2);
        $secondCode = Mail::sent(EmailVerificationCodeMail::class)->last()->code;

        $this->assertNotNull($firstRecord->fresh()->used_at);

        // First code no longer verifies because a newer code replaced it.
        $this->postJson('/api/me/email-verification/verify', [
            'code' => $firstCode,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertNull($user->fresh()->email_verified_at);

        // Latest code succeeds and logs audit activity with IP.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.42'])
            ->postJson('/api/me/email-verification/verify', [
                'code' => $secondCode,
            ])
            ->assertOk()
            ->assertJsonPath('data.email_verified_at', now()->setTimezone('Asia/Manila')->toIso8601String())
            ->assertJsonPath('message', 'Email verified successfully.');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'action' => 'email_verified',
            'module' => 'auth',
            'ip_address' => '203.0.113.42',
        ]);

        // Re-verifying after verification returns 409 conflict.
        $this->postJson('/api/me/email-verification/verify', [
            'code' => $secondCode,
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Email is already verified.');
    }

    public function test_verify_enforces_401_422_format_expiry_and_five_attempt_lockout(): void
    {
        Mail::fake();

        $this->postJson('/api/me/email-verification/verify', ['code' => '123456'])
            ->assertUnauthorized();

        $user = User::factory()->create([
            'email' => 'maria@example.com',
            'email_verified_at' => null,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        // Format validation errors (422)
        $this->postJson('/api/me/email-verification/verify', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->postJson('/api/me/email-verification/verify', ['code' => '12ab56'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // Generate an OTP and let it expire past 15 minutes.
        $expiredCode = null;
        $this->postJson('/api/me/email-verification/send')->assertOk();
        Mail::assertSent(EmailVerificationCodeMail::class, function (EmailVerificationCodeMail $mail) use (&$expiredCode): bool {
            $expiredCode = $mail->code;

            return true;
        });

        Carbon::setTestNow(now()->addMinutes(16));

        $this->postJson('/api/me/email-verification/verify', ['code' => $expiredCode])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        // Request a new OTP and exhaust 5 wrong attempts; correct code must then fail.
        Carbon::setTestNow(now()->addMinutes(2));

        $activeCode = null;
        $this->postJson('/api/me/email-verification/send')->assertOk();
        Mail::assertSent(EmailVerificationCodeMail::class, function (EmailVerificationCodeMail $mail) use (&$activeCode): bool {
            $activeCode = $mail->code;

            return true;
        });

        $wrongCode = $activeCode === '000000' ? '999999' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/me/email-verification/verify', ['code' => $wrongCode])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['code']);
        }

        // Advance past the 1-minute verify throttle window so attempt #6 hits the invalidated OTP check.
        Carbon::setTestNow(now()->addMinutes(2));

        $this->postJson('/api/me/email-verification/verify', ['code' => $activeCode])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_email_verification_endpoints_enforce_rate_limits(): void
    {
        Mail::fake();

        $user = User::factory()->create([
            'email' => 'throttle@example.com',
            'email_verified_at' => null,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/me/email-verification/send')->assertOk();
        }

        $this->postJson('/api/me/email-verification/send')->assertStatus(429);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/me/email-verification/verify', ['code' => '000000'])
                ->assertUnprocessable();
        }

        $this->postJson('/api/me/email-verification/verify', ['code' => '000000'])
            ->assertStatus(429);
    }
}
