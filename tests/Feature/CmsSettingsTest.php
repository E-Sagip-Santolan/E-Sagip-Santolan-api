<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\CmsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CmsSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_app_config_returns_grouped_defaults(): void
    {
        $this->seed(CmsSettingSeeder::class);

        $this->getJson('/api/app-config')
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonPath('data.branding.org_name', 'Barangay Santolan BDRRMC')
            ->assertJsonPath('data.branding.primary_color', '#246BFD')
            ->assertJsonPath('data.rules.min_volunteer_age', 18)
            ->assertJsonPath('data.rules.id_retention_days', 30);
    }

    public function test_superadmin_can_view_and_update_cms_settings_with_audit_log(): void
    {
        $this->seed(CmsSettingSeeder::class);

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($superadmin);

        $this->getJson('/api/admin/cms')
            ->assertOk()
            ->assertJsonPath('message', 'OK')
            ->assertJsonStructure([
                'data' => [
                    ['key', 'group', 'label', 'value', 'value_type', 'updated_at'],
                ],
            ]);

        $this->putJson('/api/admin/cms', [
            'settings' => [
                ['key' => 'org_name', 'value' => '  Philippine Red Cross - Marikina Chapter  '],
                ['key' => 'primary_color', 'value' => '#DC2626'],
                ['key' => 'min_volunteer_age', 'value' => '18'],
            ],
        ])->assertOk()
            ->assertJsonPath('message', 'CMS settings updated.');

        $this->getJson('/api/app-config')
            ->assertOk()
            ->assertJsonPath('data.branding.org_name', 'Philippine Red Cross - Marikina Chapter')
            ->assertJsonPath('data.branding.primary_color', '#DC2626');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $superadmin->id,
            'action' => 'cms_updated',
            'module' => 'system',
        ]);
    }

    public function test_unauthenticated_requests_are_rejected_with_401(): void
    {
        $this->getJson('/api/admin/cms')->assertUnauthorized();
        $this->putJson('/api/admin/cms', [
            'settings' => [['key' => 'org_name', 'value' => 'Test']],
        ])->assertUnauthorized();
    }

    public function test_volunteer_and_regular_admin_receive_403(): void
    {
        $this->seed(CmsSettingSeeder::class);

        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($volunteer);
        $this->getJson('/api/admin/cms')->assertForbidden();
        $this->putJson('/api/admin/cms', [
            'settings' => [['key' => 'org_name', 'value' => 'Test']],
        ])->assertForbidden();

        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/cms')->assertForbidden();
        $this->putJson('/api/admin/cms', [
            'settings' => [['key' => 'org_name', 'value' => 'Test']],
        ])->assertForbidden();
    }

    public function test_update_cms_validates_keys_colors_and_integers(): void
    {
        $this->seed(CmsSettingSeeder::class);

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);

        Sanctum::actingAs($superadmin);

        $this->putJson('/api/admin/cms', ['settings' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['settings']);

        $this->putJson('/api/admin/cms', [
            'settings' => [['key' => 'unknown_key', 'value' => 'abc']],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['settings.0.key']);

        $this->putJson('/api/admin/cms', [
            'settings' => [['key' => 'primary_color', 'value' => 'red']],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['settings.0.value']);

        $this->putJson('/api/admin/cms', [
            'settings' => [['key' => 'min_volunteer_age', 'value' => '0']],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['settings.0.value']);
    }
}
