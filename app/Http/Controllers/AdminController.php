<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAdminRequest;
use App\Http\Requests\UpdateAdminRequest;
use App\Http\Resources\AdminResource;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminController extends Controller
{
    /**
     * List admin and superadmin accounts (superadmin only).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 15);

        $admins = User::query()
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPERADMIN])
            ->with('adminPermissions')
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'data' => AdminResource::collection($admins->items()),
            'message' => 'OK',
            'meta' => [
                'page' => $admins->currentPage(),
                'per_page' => $admins->perPage(),
                'total' => $admins->total(),
                'last_page' => $admins->lastPage(),
            ],
        ], 200);
    }

    /**
     * Create a new admin or superadmin account (superadmin only) and log the action.
     */
    public function store(StoreAdminRequest $request): JsonResponse
    {
        $data = $request->validated();

        $admin = DB::transaction(function () use ($request, $data) {
            $admin = User::create([
                'name' => trim($data['name']),
                'email' => strtolower(trim($data['email'])),
                'password' => $data['password'],
                'role' => $data['role'],
                'status' => User::STATUS_APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'is_active' => true,
                'must_change_password' => true,
            ]);

            if ($admin->isAdmin() && ! empty($data['permissions'])) {
                $this->syncPermissions($admin, $data['permissions']);
            }

            ActivityLogger::log(
                $request->user(),
                'admin_created',
                'admins',
                "Created {$admin->role} #{$admin->id} ({$admin->email}).",
            );

            return $admin;
        });

        $admin->load('adminPermissions');

        return response()->json([
            'data' => new AdminResource($admin),
            'message' => 'Admin created.',
        ], 201);
    }

    /**
     * Update an existing admin account (superadmin only) and log the action.
     */
    public function update(UpdateAdminRequest $request, int $id): JsonResponse
    {
        $admin = User::whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPERADMIN])->find($id);

        if (! $admin) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data = $request->validated();

        // Prevent a superadmin from locking themselves out by disabling or demoting their own account.
        if ($admin->id === $request->user()->id) {
            $selfErrors = [];

            if (array_key_exists('is_active', $data) && ! (bool) $data['is_active']) {
                $selfErrors['is_active'] = ['You cannot disable your own superadmin account.'];
            }

            if (array_key_exists('role', $data) && $data['role'] !== User::ROLE_SUPERADMIN) {
                $selfErrors['role'] = ['You cannot demote your own superadmin account.'];
            }

            if ($selfErrors !== []) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => $selfErrors,
                ], 422);
            }
        }

        // Require Superadmin password re-confirmation when changing role or effective permissions.
        $roleChanged = array_key_exists('role', $data) && $data['role'] !== $admin->role;
        $nextRole = $data['role'] ?? $admin->role;
        $permissionsChanged = false;

        if ($nextRole === User::ROLE_ADMIN && array_key_exists('permissions', $data)) {
            $nextPermissions = array_values(array_unique($data['permissions']));
            sort($nextPermissions);
            $permissionsChanged = $nextPermissions !== $admin->permissionNames();
        }

        if ($roleChanged || $permissionsChanged) {
            $providedPassword = $request->input('current_password');

            if (! is_string($providedPassword) || $providedPassword === '') {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'current_password' => ['Re-enter your Superadmin password to confirm role or permission changes.'],
                    ],
                ], 422);
            }

            if (! Hash::check($providedPassword, $request->user()->password)) {
                return response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'current_password' => ['Your current password is incorrect.'],
                    ],
                ], 422);
            }
        }

        DB::transaction(function () use ($request, $admin, $data) {
            $updates = [];

            if (array_key_exists('name', $data)) {
                $updates['name'] = trim($data['name']);
            }

            if (array_key_exists('role', $data)) {
                $updates['role'] = $data['role'];
            }

            if (array_key_exists('is_active', $data)) {
                $updates['is_active'] = (bool) $data['is_active'];
            }

            if ($updates !== []) {
                $admin->update($updates);
            }

            // Revoke all Sanctum tokens immediately when an admin account is disabled.
            if (array_key_exists('is_active', $data) && ! (bool) $data['is_active']) {
                $admin->tokens()->delete();
            }

            if ($admin->isSuperadmin()) {
                $admin->adminPermissions()->delete();
            } elseif (array_key_exists('permissions', $data)) {
                $this->syncPermissions($admin, $data['permissions']);
            }

            $changes = [];

            if (array_key_exists('permissions', $data) && $admin->isAdmin()) {
                $changes[] = 'permissions updated';
            }

            if (array_key_exists('is_active', $data)) {
                $changes[] = (bool) $data['is_active'] ? 'reactivated' : 'deactivated';
            }

            if (array_key_exists('name', $data)) {
                $changes[] = 'name updated';
            }

            if (array_key_exists('role', $data)) {
                $changes[] = 'role updated';
            }

            $summary = $changes !== [] ? ' ('.implode(', ', $changes).')' : '';

            ActivityLogger::log(
                $request->user(),
                'admin_updated',
                'admins',
                "Updated {$admin->role} #{$admin->id} ({$admin->email}){$summary}.",
            );
        });

        $admin->refresh()->load('adminPermissions');

        return response()->json([
            'data' => new AdminResource($admin),
            'message' => 'Admin updated.',
        ], 200);
    }

    /**
     * Replace the assigned permission rows for an admin account.
     *
     * @param  array<int, string>  $permissions
     */
    private function syncPermissions(User $admin, array $permissions): void
    {
        $unique = array_values(array_unique($permissions));

        $admin->adminPermissions()->delete();

        if ($unique !== []) {
            $admin->adminPermissions()->createMany(
                array_map(fn (string $permission) => ['permission' => $permission], $unique)
            );
        }
    }
}
