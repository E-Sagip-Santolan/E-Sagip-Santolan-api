<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\AppHelpEntry;
use App\Models\User;
use Database\Seeders\AppHelpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAppHelpEntriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_admin_can_crud_app_help_entries_and_logs_audit_actions(): void
    {
        $publisher = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $publisher->adminPermissions()->create(['permission' => AdminPermission::COMMUNITY_PUBLISHING]);

        Sanctum::actingAs($publisher);

        $created = $this->postJson('/api/admin/app-help-entries', [
            'title' => '  How to Verify Your Email  ',
            'body' => '  Open Profile and request a 6-digit OTP code.  ',
            'keywords' => '  email, verify, otp  ',
        ])->assertCreated()
            ->assertJsonPath('data.title', 'How to Verify Your Email')
            ->assertJsonPath('data.body', 'Open Profile and request a 6-digit OTP code.')
            ->assertJsonPath('data.keywords', 'email, verify, otp')
            ->assertJsonPath('message', 'App help entry created.');

        $id = $created->json('data.id');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $publisher->id,
            'action' => 'community_created',
            'module' => 'Community',
        ]);

        $this->getJson('/api/admin/app-help-entries')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);

        $this->putJson("/api/admin/app-help-entries/{$id}", [
            'title' => 'How to Verify Email OTP',
        ])->assertOk()
            ->assertJsonPath('data.title', 'How to Verify Email OTP')
            ->assertJsonPath('message', 'App help entry updated.');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $publisher->id,
            'action' => 'content_updated',
            'module' => 'Community',
        ]);

        $this->deleteJson("/api/admin/app-help-entries/{$id}")
            ->assertOk()
            ->assertExactJson([
                'data' => ['id' => $id],
                'message' => 'Deleted.',
            ]);

        $this->assertDatabaseMissing('app_help_entries', ['id' => $id]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $publisher->id,
            'action' => 'content_deleted',
            'module' => 'Community',
        ]);
    }

    public function test_app_help_entries_enforce_401_403_404_and_422_guards(): void
    {
        $this->getJson('/api/admin/app-help-entries')->assertUnauthorized();
        $this->postJson('/api/admin/app-help-entries', [
            'title' => 'Help',
            'body' => 'Body',
        ])->assertUnauthorized();

        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($volunteer);
        $this->getJson('/api/admin/app-help-entries')->assertForbidden();

        $otherAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $otherAdmin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);
        Sanctum::actingAs($otherAdmin);
        $this->postJson('/api/admin/app-help-entries', [
            'title' => 'Help',
            'body' => 'Body',
        ])->assertForbidden();

        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        Sanctum::actingAs($superadmin);

        // 422 missing required fields & oversized keywords
        $this->postJson('/api/admin/app-help-entries', [
            'keywords' => str_repeat('a', 501),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'body', 'keywords']);

        // 404 missing record on update/delete
        $this->putJson('/api/admin/app-help-entries/99999', ['title' => 'Missing'])->assertNotFound();
        $this->deleteJson('/api/admin/app-help-entries/99999')->assertNotFound();

        $entry = AppHelpEntry::create([
            'title' => 'Valid Title',
            'body' => 'Valid Body',
        ]);

        // 422 empty title on update
        $this->putJson("/api/admin/app-help-entries/{$entry->id}", [
            'title' => '',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['title']);
    }

    public function test_app_help_seeder_runs_idempotently_even_in_production_and_feeds_guide(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->artisan('db:seed', [
                '--class' => AppHelpSeeder::class,
                '--force' => true,
            ])->assertSuccessful();

            $this->artisan('db:seed', [
                '--class' => AppHelpSeeder::class,
                '--force' => true,
            ])->assertSuccessful();
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $this->assertSame(8, AppHelpEntry::query()->count());
        $this->assertDatabaseHas('app_help_entries', [
            'title' => 'How to Check In with an Operation Code',
        ]);
    }
}
