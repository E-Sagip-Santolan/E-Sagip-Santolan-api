<?php

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_change_password_clears_flag_and_revokes_other_tokens(): void
    {
        $admin = User::factory()->create([
            'email' => 'new.admin@example.com',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'must_change_password' => true,
            'password' => 'TempPass123',
        ]);

        $currentToken = $admin->createToken('admin-portal-1');
        $otherDeviceToken = $admin->createToken('admin-portal-2');

        $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])
            ->postJson('/api/me/change-password', [
                'current_password' => 'TempPass123',
                'password' => 'StrongPass456',
                'password_confirmation' => 'StrongPass456',
            ])
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'must_change_password' => false,
                ],
                'message' => 'Password updated successfully.',
            ]);

        $fresh = $admin->fresh();
        $this->assertFalse($fresh->must_change_password);
        $this->assertTrue(Hash::check('StrongPass456', $fresh->password));

        // Active session remains valid while other devices are revoked.
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherDeviceToken->accessToken->id]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'password_changed',
            'module' => 'auth',
            'ip_address' => '203.0.113.90',
        ]);

        // GET /api/me reflects cleared flag and other device token gets 401.
        $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.must_change_password', false);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$otherDeviceToken->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_change_password_enforces_401_and_422_validation_rules(): void
    {
        $volunteer = User::factory()->create([
            'role' => User::ROLE_VOLUNTEER,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'password' => 'Password123',
        ]);

        $this->postJson('/api/me/change-password', [
            'current_password' => 'Password123',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertUnauthorized();

        Sanctum::actingAs($volunteer);

        // Wrong current_password
        $this->postJson('/api/me/change-password', [
            'current_password' => 'WrongPass123',
            'password' => 'NewPassword456',
            'password_confirmation' => 'NewPassword456',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        // Reusing the same password
        $this->postJson('/api/me/change-password', [
            'current_password' => 'Password123',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        // Weak password and missing confirmation
        $this->postJson('/api/me/change-password', [
            'current_password' => 'Password123',
            'password' => 'weak',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_creating_admin_sets_must_change_password_and_superadmin_creation_requires_password_confirmation(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'password' => 'SuperPass123',
        ]);

        Sanctum::actingAs($superadmin);

        // Normal admin created -> must_change_password = true without requiring superadmin password confirmation.
        $this->postJson('/api/admins', [
            'name' => 'New Admin',
            'email' => 'created.admin@example.com',
            'password' => 'TempAdmin123',
            'role' => User::ROLE_ADMIN,
            'permissions' => [AdminPermission::VOLUNTEER_APPROVALS],
        ])->assertCreated()
            ->assertJsonPath('data.must_change_password', true);

        $this->postJson('/api/admin/login', [
            'email' => 'created.admin@example.com',
            'password' => 'TempAdmin123',
        ])->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);

        // Provisioning a Superadmin requires valid current_password.
        $this->postJson('/api/admins', [
            'name' => 'Another Super',
            'email' => 'super2@example.com',
            'password' => 'TempSuper123',
            'role' => User::ROLE_SUPERADMIN,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->postJson('/api/admins', [
            'name' => 'Another Super',
            'email' => 'super2@example.com',
            'password' => 'TempSuper123',
            'role' => User::ROLE_SUPERADMIN,
            'current_password' => 'WrongPass123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->postJson('/api/admins', [
            'name' => 'Another Super',
            'email' => 'super2@example.com',
            'password' => 'TempSuper123',
            'role' => User::ROLE_SUPERADMIN,
            'current_password' => 'SuperPass123',
        ])->assertCreated()
            ->assertJsonPath('data.role', User::ROLE_SUPERADMIN)
            ->assertJsonPath('data.must_change_password', true);
    }

    public function test_updating_admin_role_or_permissions_requires_superadmin_password_while_status_toggle_does_not(): void
    {
        $superadmin = User::factory()->create([
            'role' => User::ROLE_SUPERADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'password' => 'SuperPass123',
        ]);

        $admin = User::factory()->create([
            'name' => 'Existing Admin',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
        ]);
        $admin->adminPermissions()->create(['permission' => AdminPermission::VOLUNTEER_APPROVALS]);

        Sanctum::actingAs($superadmin);

        // Sending identical role & permissions while toggling is_active succeeds without current_password.
        $this->putJson("/api/admins/{$admin->id}", [
            'name' => 'Existing Admin',
            'role' => User::ROLE_ADMIN,
            'permissions' => [AdminPermission::VOLUNTEER_APPROVALS],
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.is_active', false);

        // Changing permissions without current_password returns 422.
        $this->putJson("/api/admins/{$admin->id}", [
            'permissions' => [AdminPermission::OPERATION_MANAGEMENT],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        // Changing role with wrong current_password returns 422.
        $this->putJson("/api/admins/{$admin->id}", [
            'role' => User::ROLE_SUPERADMIN,
            'current_password' => 'WrongPass123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        // Providing valid current_password allows permission + role changes.
        $this->putJson("/api/admins/{$admin->id}", [
            'role' => User::ROLE_ADMIN,
            'permissions' => [AdminPermission::OPERATION_MANAGEMENT],
            'is_active' => true,
            'current_password' => 'SuperPass123',
        ])->assertOk()
            ->assertJsonPath('data.permissions', [AdminPermission::OPERATION_MANAGEMENT]);
    }

    public function test_must_change_password_blocks_protected_routes_until_rotated(): void
    {
        $admin = User::factory()->create([
            'email' => 'temp.admin@example.com',
            'role' => User::ROLE_ADMIN,
            'status' => User::STATUS_APPROVED,
            'is_active' => true,
            'must_change_password' => true,
            'password' => 'TempPass123',
        ]);

        Sanctum::actingAs($admin);

        // Protected endpoints are blocked with 403 while must_change_password is true.
        $this->getJson('/api/admin/dashboard')
            ->assertForbidden()
            ->assertJsonPath('message', 'You must change your temporary password before continuing.');

        $this->getJson('/api/operations')
            ->assertForbidden()
            ->assertJsonPath('message', 'You must change your temporary password before continuing.');

        $this->putJson('/api/me', ['name' => 'Blocked Update'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You must change your temporary password before continuing.');

        // Allowed escape-hatch endpoints still succeed.
        $this->getJson('/api/me')->assertOk();

        $this->postJson('/api/me/change-password', [
            'current_password' => 'TempPass123',
            'password' => 'RotatedPass456',
            'password_confirmation' => 'RotatedPass456',
        ])->assertOk()
            ->assertJsonPath('data.must_change_password', false);

        // Once rotated, protected endpoints work normally.
        $this->getJson('/api/admin/dashboard')->assertOk();
    }
}
