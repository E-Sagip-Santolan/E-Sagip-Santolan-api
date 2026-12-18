<?php

namespace Tests\Feature;

use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_logout_all_revokes_every_token_for_caller_without_affecting_other_users(): void
    {
        $caller = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $otherUser = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $tokenOne = $caller->createToken('mobile-1');
        $tokenTwo = $caller->createToken('mobile-2');
        $otherToken = $otherUser->createToken('admin-portal');

        $this->withHeader('Authorization', 'Bearer '.$tokenOne->plainTextToken)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.80'])
            ->postJson('/api/logout-all')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'revoked_tokens' => 2,
                ],
                'message' => 'Logged out from all devices.',
            ]);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenOne->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenTwo->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherToken->accessToken->id]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $caller->id,
            'action' => 'logout_all',
            'module' => 'auth',
            'ip_address' => '203.0.113.80',
        ]);

        // Both revoked caller tokens now fail with 401 while the other user remains signed in.
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tokenTwo->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$otherToken->plainTextToken)
            ->getJson('/api/me')
            ->assertOk();
    }

    public function test_logout_all_requires_authentication(): void
    {
        $this->postJson('/api/logout-all')->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer bad-token')
            ->postJson('/api/logout-all')
            ->assertUnauthorized();
    }

    public function test_sanctum_tokens_expire_after_configured_seven_day_ttl(): void
    {
        $this->assertSame(10080, config('sanctum.expiration'));

        Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'Asia/Manila'));

        $user = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $token = $user->createToken('mobile')->plainTextToken;

        // Valid within 7 days.
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'Asia/Manila'));
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertOk();

        // Expired after 7 days + 1 minute.
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:01:00', 'Asia/Manila'));
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_api_responses_include_security_headers_and_preserve_skills_public_cache(): void
    {
        Skill::create(['name' => 'First Aid', 'category' => 'Medical']);

        $user = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        // Unauthenticated error response still carries API hardening headers + no-store.
        $unauth = $this->getJson('/api/me')->assertUnauthorized();
        $unauth->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->assertStringContainsString('no-store', (string) $unauth->headers->get('Cache-Control'));

        // Authenticated profile response is never cached.
        $auth = $this->actingAs($user)->getJson('/api/me')->assertOk();
        $auth->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', (string) $auth->headers->get('Cache-Control'));

        // Public /api/skills keeps its public max-age=3600 cache while gaining hardening headers.
        $skills = $this->getJson('/api/skills')->assertOk();
        $skills->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Cache-Control', 'max-age=3600, public');
    }
}
