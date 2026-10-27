<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Support\Permissions;
use App\Support\Roles;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class RoleController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $this->authorize(Permissions::STAFF_VIEW_ANY);

        $roles = Role::with('permissions:id,name')
            ->where('name', '!=', Roles::MEMBER)
            ->get();

        return $this->successResponse(
            data: $roles->map(fn (Role $role) => $this->format($role)),
            message: 'Roles retrieved successfully.'
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize(Permissions::ROLES_MANAGE_PERMISSIONS);

        $request->validate([
            'name' => ['required', 'string', 'max:50', 'unique:roles,name'],
        ]);

        $role = Role::create(['name' => $request->input('name'), 'guard_name' => 'web']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse(
            data: $this->format($role->load('permissions')),
            message: 'Role created successfully.',
            code: Response::HTTP_CREATED
        );
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        $this->authorize(Permissions::ROLES_MANAGE_PERMISSIONS);
        $this->guardImmutable($role);

        $request->validate([
            'name' => ['required', 'string', 'max:50', 'unique:roles,name,'.$role->id],
        ]);

        $role->update(['name' => $request->input('name')]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse(
            data: $this->format($role->load('permissions')),
            message: 'Role updated successfully.'
        );
    }

    public function destroy(Role $role): JsonResponse
    {
        $this->authorize(Permissions::ROLES_MANAGE_PERMISSIONS);
        $this->guardImmutable($role);

        abort_if(
            $role->users()->count() > 0,
            Response::HTTP_CONFLICT,
            'Cannot delete a role that is assigned to staff members.'
        );

        $role->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->successResponse(message: 'Role deleted successfully.');
    }

    private function guardImmutable(Role $role): void
    {
        abort_if(
            in_array($role->name, Roles::immutable(), true),
            Response::HTTP_FORBIDDEN,
            "The '{$role->name}' role cannot be modified or deleted."
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function format(Role $role): array
    {
        return [
            'id'          => $role->id,
            'name'        => $role->name,
            'immutable'   => in_array($role->name, Roles::immutable(), true),
            'permissions' => $role->permissions->pluck('name')->sort()->values(),
        ];
    }
}
