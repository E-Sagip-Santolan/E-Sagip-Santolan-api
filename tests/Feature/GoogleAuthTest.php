<?php

namespace Tests\Feature;

use App\Models\Skill;
use App\Models\User;
use App\Models\VolunteerProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'test-google-client-id.apps.googleusercontent.com';

    private const ONE_BY_ONE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 14:00:00', 'Asia/Manila'));
        config(['services.google.client_id' => self::CLIENT_ID]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_google_signin_prompts_registration_for_new_resident_and_completes_register_with_verified_email(): void
    {
        $skill = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $this->fakeValidGoogleToken('sub-new-100', 'new.resident@gmail.com', 'Juan Dela Cruz');

        // Step 1: New resident checks in with Google -> needs_registration: true (no account created yet).
        $this->postJson('/api/auth/google', [
            'id_token' => 'fake-google-id-token-value',
        ])->assertOk()
            ->assertExactJson([
                'data' => [
                    'needs_registration' => true,
                    'google_profile' => [
                        'name' => 'Juan Dela Cruz',
                        'email' => 'new.resident@gmail.com',
                    ],
                ],
                'message' => 'Complete volunteer registration to continue.',
            ]);

        $this->assertDatabaseMissing('users', ['email' => 'new.resident@gmail.com']);

        // Step 2: Register with google_id_token -> auto-links google_id, sets auth_provider = google and email_verified_at.
        $rawBytes = base64_decode(self::ONE_BY_ONE_PNG, true);

        $this->post('/api/register', [
            'name' => 'Juan Dela Cruz',
            'email' => 'new.resident@gmail.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => true,
            'availability' => VolunteerProfile::AVAILABILITY_AVAILABLE,
            'skills' => [$skill->id],
            'consent' => true,
            'policy_version' => '1.1',
            'valid_id' => UploadedFile::fake()->createWithContent('id.png', $rawBytes),
            'google_id_token' => 'fake-google-id-token-value',
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.user.auth_provider', User::AUTH_PROVIDER_GOOGLE)
            ->assertJsonPath('data.user.google_linked', true)
            ->assertJsonMissingPath('data.user.google_id');

        $created = User::where('email', 'new.resident@gmail.com')->firstOrFail();
        $this->assertSame('sub-new-100', $created->google_id);
        $this->assertSame(User::AUTH_PROVIDER_GOOGLE, $created->auth_provider);
        $this->assertNotNull($created->email_verified_at);

        // Step 3: Subsequent Google sign-in returns token + user directly.
        $this->postJson('/api/auth/google', [
            'id_token' => 'fake-google-id-token-value',
        ])->assertOk()
            ->assertJsonPath('data.needs_registration', false)
            ->assertJsonPath('data.user.id', $created->id)
            ->assertJsonPath('data.user.google_linked', true)
            ->assertJsonMissingPath('data.user.google_id');
    }

    public function test_google_signin_auto_links_existing_local_volunteer_by_email_and_enforces_security_guards(): void
    {
        $volunteer = User::factory()->create([
            'email' => 'maria@gmail.com',
            'email_verified_at' => null,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->fakeGoogleTokens([
            'fake-google-id-token-value' => $this->validTokenPayload('sub-maria-200', 'maria@gmail.com', 'Maria Santos'),
            'fake-google-id-token-other' => $this->validTokenPayload('sub-other-999', 'maria@gmail.com', 'Maria Santos'),
            'fake-wrong-aud-token' => [
                'aud' => 'wrong-client-id.apps.googleusercontent.com',
                'iss' => 'https://accounts.google.com',
                'sub' => 'sub-bad',
                'email' => 'bad@gmail.com',
                'email_verified' => 'true',
                'exp' => (string) now()->addHour()->getTimestamp(),
            ],
            'fake-admin-token' => $this->validTokenPayload('sub-admin-1', 'admin.google@gmail.com', 'Admin User'),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.15'])
            ->postJson('/api/auth/google', [
                'id_token' => 'fake-google-id-token-value',
            ])
            ->assertOk()
            ->assertJsonPath('data.needs_registration', false)
            ->assertJsonPath('data.user.google_linked', true)
            ->assertJsonPath('data.user.auth_provider', User::AUTH_PROVIDER_LOCAL);

        $fresh = $volunteer->fresh();
        $this->assertSame('sub-maria-200', $fresh->google_id);
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'login',
            'module' => 'auth',
            'ip_address' => '203.0.113.15',
        ]);

        // Different Google account claiming the same email -> 409 conflict.
        $this->postJson('/api/auth/google', [
            'id_token' => 'fake-google-id-token-other',
        ])->assertStatus(409);

        // Wrong audience -> 401.
        $this->postJson('/api/auth/google', [
            'id_token' => 'fake-wrong-aud-token',
        ])->assertUnauthorized();

        // Admin / archived / soft-deleted accounts -> 403.
        User::factory()->create([
            'email' => 'admin.google@gmail.com',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $this->postJson('/api/auth/google', [
            'id_token' => 'fake-admin-token',
        ])->assertForbidden();

        // Missing id_token -> 422.
        $this->postJson('/api/auth/google', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_token']);
    }

    public function test_volunteer_can_link_google_account_and_guards_reject_401_403_409_and_422(): void
    {
        $volunteer = User::factory()->create([
            'email' => 'pedro@gmail.com',
            'email_verified_at' => null,
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        $this->fakeGoogleTokens([
            'fake-token-mismatch' => $this->validTokenPayload('sub-pedro-mismatch', 'other@gmail.com', 'Other User'),
            'fake-token-valid-pedro' => $this->validTokenPayload('sub-pedro-300', 'pedro@gmail.com', 'Pedro Reyes'),
        ]);

        // 401 unauthenticated
        $this->postJson('/api/me/google/link', ['id_token' => 'fake-token-12345'])->assertUnauthorized();

        // 403 admin caller
        $admin = User::factory()->create([
            'email' => 'admin.link@gmail.com',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/me/google/link', ['id_token' => 'fake-token-12345'])->assertForbidden();

        Sanctum::actingAs($volunteer);

        // 422 missing id_token
        $this->postJson('/api/me/google/link', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id_token']);

        // 409 email mismatch
        $this->postJson('/api/me/google/link', ['id_token' => 'fake-token-mismatch'])->assertStatus(409);

        // 200 valid link
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.55'])
            ->postJson('/api/me/google/link', ['id_token' => 'fake-token-valid-pedro'])
            ->assertOk()
            ->assertJsonPath('data.google_linked', true)
            ->assertJsonPath('data.auth_provider', User::AUTH_PROVIDER_LOCAL)
            ->assertJsonPath('message', 'Google account linked.');

        $this->assertSame('sub-pedro-300', $volunteer->fresh()->google_id);
        $this->assertNotNull($volunteer->fresh()->email_verified_at);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $volunteer->id,
            'action' => 'google_linked',
            'module' => 'auth',
            'ip_address' => '203.0.113.55',
        ]);

        // 409 already linked
        $this->postJson('/api/me/google/link', ['id_token' => 'fake-token-valid-pedro'])->assertStatus(409);
    }

    private function fakeValidGoogleToken(string $sub, string $email, string $name): void
    {
        $this->fakeGoogleTokens([
            'fake-google-id-token-value' => $this->validTokenPayload($sub, $email, $name),
        ]);
    }

    /**
     * Register a single Google tokeninfo fake mapping id_token strings to payloads.
     *
     * @param  array<string, array<string, string>>  $tokenPayloads
     */
    private function fakeGoogleTokens(array $tokenPayloads): void
    {
        Http::fake(function (HttpClientRequest $request) use ($tokenPayloads) {
            $token = $request->data()['id_token'] ?? '';

            if (! array_key_exists($token, $tokenPayloads)) {
                return Http::response(['error_description' => 'Invalid Value'], 400);
            }

            return Http::response($tokenPayloads[$token], 200);
        });
    }

    /**
     * Build a valid Google tokeninfo payload for tests.
     *
     * @return array<string, string>
     */
    private function validTokenPayload(string $sub, string $email, string $name): array
    {
        return [
            'aud' => self::CLIENT_ID,
            'iss' => 'https://accounts.google.com',
            'sub' => $sub,
            'email' => $email,
            'email_verified' => 'true',
            'name' => $name,
            'exp' => (string) now()->addHour()->getTimestamp(),
        ];
    }
}
