<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\Operation;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OperationScanPaperTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_with_operation_management_can_scan_paper_form_into_draft(): void
    {
        config()->set('services.gemini.key', 'test-gemini-key');
        config()->set('services.gemini.model', 'gemini-3.1-flash-lite');

        $admin = $this->createAdminWithOperationPermission();
        $firstAid = Skill::create(['name' => 'First Aid', 'category' => 'Medical']);
        $logistics = Skill::create(['name' => 'Logistics', 'category' => 'Support']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'title' => '  Flood Relief Distribution  ',
                                        'description' => 'Distribute relief packs in Zone 3.',
                                        'location' => 'Santolan Multi-Purpose Hall',
                                        'starts_at' => '2026-12-15 08:00:00',
                                        'ends_at' => '2026-12-15 12:00:00',
                                        'volunteer_slots' => 15,
                                        'skills' => [$firstAid->id, 99999, $logistics->id, $firstAid->id],
                                        'safety_reminder' => 'Wear boots and bring drinking water.',
                                        'warnings' => ['Verify handwritten slot count.'],
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $image = $this->fakePng('paperwork.png');

        $this->actingAs($admin)
            ->post('/api/operations/scan-paper', ['image' => $image], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('message', 'Paper form scanned. Review the extracted fields before creating the operation.')
            ->assertJsonPath('data.title', 'Flood Relief Distribution')
            ->assertJsonPath('data.description', 'Distribute relief packs in Zone 3.')
            ->assertJsonPath('data.location', 'Santolan Multi-Purpose Hall')
            ->assertJsonPath('data.starts_at', '2026-12-15T08:00:00+08:00')
            ->assertJsonPath('data.ends_at', '2026-12-15T12:00:00+08:00')
            ->assertJsonPath('data.volunteer_slots', 15)
            ->assertJsonPath('data.skills', [$firstAid->id, $logistics->id])
            ->assertJsonPath('data.safety_reminder', 'Wear boots and bring drinking water.')
            ->assertJsonPath('data.warnings', ['Verify handwritten slot count.']);

        $this->assertSame(0, Operation::query()->count());
    }

    public function test_superadmin_can_scan_paper_form(): void
    {
        config()->set('services.gemini.key', 'test-gemini-key');
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'title' => 'Clean-Up Drive',
                                        'description' => null,
                                        'location' => 'Barangay Hall',
                                        'starts_at' => null,
                                        'ends_at' => null,
                                        'volunteer_slots' => 10,
                                        'skills' => [],
                                        'safety_reminder' => null,
                                        'warnings' => ['Start and end times are missing.'],
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($superadmin)
            ->post('/api/operations/scan-paper', [
                'image' => $this->fakePng('form.png'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Clean-Up Drive')
            ->assertJsonPath('data.warnings', ['Start and end times are missing.']);
    }

    public function test_scan_paper_requires_authentication(): void
    {
        $this->postJson('/api/operations/scan-paper', [])->assertUnauthorized();
    }

    public function test_scan_paper_forbids_volunteers_disabled_admins_and_admins_without_permission(): void
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $disabledAdmin = $this->createAdminWithOperationPermission(['is_active' => false]);
        $adminWithoutPermission = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        foreach ([$volunteer, $disabledAdmin, $adminWithoutPermission] as $user) {
            $this->actingAs($user)
                ->post('/api/operations/scan-paper', [
                    'image' => $this->fakePng('form.png'),
                ], ['Accept' => 'application/json'])
                ->assertForbidden();
        }
    }

    public function test_scan_paper_returns_422_for_missing_invalid_or_oversized_image(): void
    {
        $admin = $this->createAdminWithOperationPermission();

        $this->actingAs($admin)
            ->postJson('/api/operations/scan-paper', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);

        $this->actingAs($admin)
            ->post('/api/operations/scan-paper', [
                'image' => UploadedFile::fake()->create('form.pdf', 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);

        $this->actingAs($admin)
            ->post('/api/operations/scan-paper', [
                'image' => UploadedFile::fake()->create('huge.jpg', 6000, 'image/jpeg'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);
    }

    public function test_scan_paper_returns_503_when_gemini_is_unconfigured_or_fails(): void
    {
        $admin = $this->createAdminWithOperationPermission();
        $image = $this->fakePng('form.png');

        config()->set('services.gemini.key', '');

        $this->actingAs($admin)
            ->post('/api/operations/scan-paper', ['image' => $image], ['Accept' => 'application/json'])
            ->assertStatus(503);

        config()->set('services.gemini.key', 'test-gemini-key');
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([], 503),
        ]);

        $this->actingAs($admin)
            ->post('/api/operations/scan-paper', ['image' => $this->fakePng('form2.png')], ['Accept' => 'application/json'])
            ->assertStatus(503);
    }

    private function fakePng(string $filename): UploadedFile
    {
        $rawPng = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );

        return UploadedFile::fake()->createWithContent($filename, (string) $rawPng);
    }

    private function createAdminWithOperationPermission(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ], $attributes));
        $admin->adminPermissions()->create([
            'permission' => AdminPermission::OPERATION_MANAGEMENT,
        ]);

        return $admin;
    }
}
