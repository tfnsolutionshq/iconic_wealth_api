<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Support\Permissions;
use App\Support\Roles;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class RolePermissionController extends Controller
{
    use ApiResponse;

    /**
     * List all permissions, grouped, with flags for what the role currently holds.
     */
    public function show(Role $role): JsonResponse
    {
        $this->authorize(Permissions::ROLES_MANAGE_PERMISSIONS);
        $this->guardSuperAdmin($role);

        $assigned = $role->permissions->pluck('name')->all();
        $all      = Permission::orderBy('name')->get(['id', 'name']);

        return $this->successResponse(
            data: [
                'role'        => $role->name,
                'permissions' => $all->map(fn (Permission $p) => [
                    'id'       => $p->id,
                    'name'     => $p->name,
                    'assigned' => in_array($p->name, $assigned, true),
                ]),
            ],
            message: 'Role permissions retrieved successfully.'
        );
    }

    /**
     * Add a permission to a role.
     */
    public function add(Request $request, Role $role): JsonResponse
    {
        $this->authorize(Permissions::ROLES_MANAGE_PERMISSIONS);
        $this->guardSuperAdmin($role);

        $request->validate([
            'permission' => ['required', 'string', 'exists:permissions,name'],
        ]);

        $role->givePermissionTo($request->input('permission'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse(
            data: ['role' => $role->name, 'permission' => $request->input('permission')],
            message: 'Permission added to role.'
        );
    }

    /**
     * Remove a permission from a role.
     */
    public function remove(Request $request, Role $role): JsonResponse
    {
        $this->authorize(Permissions::ROLES_MANAGE_PERMISSIONS);
        $this->guardSuperAdmin($role);

        $request->validate([
            'permission' => ['required', 'string', 'exists:permissions,name'],
        ]);

        $role->revokePermissionTo($request->input('permission'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse(
            data: ['role' => $role->name, 'permission' => $request->input('permission')],
            message: 'Permission removed from role.'
        );
    }

    /**
     * Abort if the target role is super-admin — its permissions are immutable.
     */
    private function guardSuperAdmin(Role $role): void
    {
        abort_if($role->name === Roles::SUPER_ADMIN, Response::HTTP_FORBIDDEN, 'Super-admin permissions cannot be modified.');
    }
}
