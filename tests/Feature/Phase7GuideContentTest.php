<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\AppHelpEntry;
use App\Models\PreparednessTip;
use App\Models\User;
use Database\Seeders\AppHelpSeeder;
use Database\Seeders\CommunitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase7GuideContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase7_tables_and_seeders_are_idempotent(): void
    {
        $this->assertTrue(Schema::hasColumns('preparedness_tips', [
            'id', 'title', 'body', 'keywords', 'source', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('app_help_entries', [
            'id', 'title', 'body', 'keywords', 'created_at', 'updated_at',
        ]));

        $this->seed(CommunitySeeder::class);
        $this->seed(CommunitySeeder::class);
        $this->seed(AppHelpSeeder::class);
        $this->seed(AppHelpSeeder::class);

        $this->assertSame(9, PreparednessTip::count());
        $this->assertSame(0, PreparednessTip::whereNull('keywords')->count());
        $this->assertSame(8, AppHelpEntry::count());
        $this->assertSame(0, AppHelpEntry::whereNull('keywords')->count());
    }

    public function test_preparedness_tips_admin_endpoints_accept_and_validate_keywords(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::COMMUNITY_PUBLISHING]);

        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/admin/preparedness-tips', [
            'title' => 'Typhoon Preparation',
            'body' => 'Secure loose items outdoors and charge phones.',
            'keywords' => 'typhoon, bagyo, hangin, evacuate',
            'source' => 'BDRRMC Santolan',
        ])->assertStatus(201)
            ->assertJsonPath('data.keywords', 'typhoon, bagyo, hangin, evacuate');

        $tipId = $created->json('data.id');

        $this->putJson("/api/admin/preparedness-tips/{$tipId}", [
            'keywords' => 'typhoon, bagyo, ulan',
        ])->assertStatus(200)
            ->assertJsonPath('data.keywords', 'typhoon, bagyo, ulan');

        $this->postJson('/api/admin/preparedness-tips', [
            'title' => 'Too Long Keywords',
            'body' => 'Body',
            'keywords' => str_repeat('a', 501),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['keywords']);
    }
}
