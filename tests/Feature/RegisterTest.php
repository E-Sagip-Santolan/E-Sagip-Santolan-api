<?php

namespace Tests\Feature;

use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Minimal valid 1x1 PNG binary (works without the GD PHP extension).
     */
    private const ONE_BY_ONE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private function fakeValidId(string $filename = 'valid-id.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $filename,
            base64_decode(self::ONE_BY_ONE_PNG, true),
        );
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
            'contact_number' => '09171234567',
            'address_area' => 'Zone 1, Sgt. de Leon St., Santolan',
            'birthdate' => '2000-05-14',
            'is_resident' => 'true',
            'availability' => 'available',
            'training' => 'Red Cross Basic First Aid (2025)',
            'skills' => [],
            'consent' => 'true',
            'policy_version' => '1.0',
            'valid_id' => $this->fakeValidId(),
        ], $overrides);
    }

    public function test_volunteer_can_register_with_valid_data_and_id_upload(): void
    {
        $skill = Skill::create([
            'name' => 'First Aid',
            'category' => 'Medical',
        ]);

        $response = $this->post('/api/register', $this->validPayload([
            'skills' => [$skill->id],
        ]), ['Accept' => 'application/json']);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'token',
                    'user' => ['id', 'name', 'email', 'role', 'status', 'is_active', 'rejection_reason', 'permissions'],
                ],
                'message',
            ])
            ->assertJsonPath('data.user.role', 'volunteer')
            ->assertJsonPath('data.user.status', 'pending')
            ->assertJsonPath('data.user.is_active', true)
            ->assertJsonPath('data.user.permissions', [])
            ->assertJsonPath('message', 'Registration received. Waiting for admin approval.');

        $user = User::where('email', 'juan@example.com')->with('volunteerProfile')->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('Password123', $user->password));

        $this->assertDatabaseHas('volunteer_profiles', [
            'user_id' => $user->id,
            'contact_number' => '09171234567',
            'is_resident' => true,
            'availability' => 'available',
            'id_document_mime' => 'image/png',
        ]);
        $this->assertNotNull($user->volunteerProfile->id_document_data);
        $this->assertNotNull($user->volunteerProfile->id_document_uploaded_at);

        $this->assertDatabaseHas('volunteer_skills', [
            'user_id' => $user->id,
            'skill_id' => $skill->id,
        ]);

        $this->assertDatabaseHas('consent_records', [
            'user_id' => $user->id,
            'policy_version' => '1.0',
        ]);
    }

    public function test_register_returns_422_for_invalid_data_and_invalid_id_file(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $response = $this->post('/api/register', $this->validPayload([
            'email' => 'taken@example.com',
            'password' => 'weak',
            'password_confirmation' => 'weak',
            'birthdate' => now()->subYears(17)->toDateString(),
            'is_resident' => 'false',
            'consent' => 'false',
            'skills' => [9999],
            'valid_id' => UploadedFile::fake()->create('id.pdf', 100, 'application/pdf'),
        ]), ['Accept' => 'application/json']);

        $response->assertStatus(422)
            ->assertJsonPath('message', 'The given data was invalid.')
            ->assertJsonValidationErrors([
                'email',
                'password',
                'birthdate',
                'is_resident',
                'consent',
                'skills.0',
                'valid_id',
            ]);
    }

    public function test_register_returns_422_when_valid_id_is_missing_or_exceeds_5mb(): void
    {
        $payloadWithoutId = $this->validPayload();
        unset($payloadWithoutId['valid_id']);

        $this->post('/api/register', $payloadWithoutId, ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['valid_id']);

        $oversized = UploadedFile::fake()->create('huge.png', 5121, 'image/png');

        $this->post('/api/register', $this->validPayload([
            'email' => 'oversized@example.com',
            'valid_id' => $oversized,
        ]), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['valid_id']);
    }

    public function test_register_uses_manila_date_for_18th_birthday_cutoff(): void
    {
        // 2026-11-29 23:51:35 UTC is already 2026-11-30 07:51:35 in Asia/Manila.
        Carbon::setTestNow(Carbon::parse('2026-11-29T23:51:35Z'));

        try {
            $this->post('/api/register', $this->validPayload([
                'email' => 'turns18today@example.com',
                'birthdate' => '2008-11-30',
            ]), ['Accept' => 'application/json'])
                ->assertStatus(201);

            $this->post('/api/register', $this->validPayload([
                'email' => 'turns18tomorrow@example.com',
                'birthdate' => '2008-12-01',
            ]), ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonPath('errors.birthdate.0', 'You must be 18 or older.');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_check_email_reports_availability_validates_and_rate_limits(): void
    {
        User::factory()->create(['email' => 'existing@example.com']);

        $this->postJson('/api/register/check-email', ['email' => 'available@example.com'])
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('message', 'Email is available.');

        // Case-insensitive match catches uppercase/whitespace variants.
        $this->postJson('/api/register/check-email', ['email' => '  EXISTING@example.com  '])
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('message', 'This email is already used.');

        $this->postJson('/api/register/check-email', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        // 3 attempts already used above; 7 more reach the 10/min limit, 11th returns 429.
        for ($i = 0; $i < 7; $i++) {
            $this->postJson('/api/register/check-email', ['email' => "probe{$i}@example.com"])
                ->assertOk();
        }

        $this->postJson('/api/register/check-email', ['email' => 'probe11@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many attempts. Try again later.');
    }

    public function test_register_is_rate_limited_after_five_attempts(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/register', [])->assertStatus(422);
        }

        $this->postJson('/api/register', [])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many attempts. Try again later.');
    }
}
