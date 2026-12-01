<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Exceptions\RegistrationStepException;
use App\Exceptions\RoleAssignmentException;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

final class AssignStaffRoleAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, User $staff, string $roleName): User
    {
        if (! $staff->isStaff()) {
            throw new RegistrationStepException('The selected user is not a staff member.');
        }

        if ($actor->is($staff)) {
            throw new RoleAssignmentException('You cannot change your own role.');
        }

        if ($staff->hasRole(Roles::SUPER_ADMIN) && ! $actor->hasRole(Roles::SUPER_ADMIN)) {
            throw new RoleAssignmentException('Only a super administrator can change the role of a super administrator.');
        }

        $role = $this->resolveRole($roleName);

        if ($role->name === Roles::SUPER_ADMIN && ! $actor->hasRole(Roles::SUPER_ADMIN)) {
            throw new RoleAssignmentException('Only a super administrator can assign the super administrator role.');
        }

        return DB::transaction(function () use ($actor, $staff, $role): User {
            $previousRoles = $staff->getRoleNames()->all();

            $staff->syncRoles([$role]);

            $this->auditLogger->log(
                actor: $actor,
                action: 'staff.role-assigned',
                auditable: $staff,
                payload: [
                    'previous_roles' => $previousRoles,
                    'role' => $role->name,
                ],
            );

            return $staff->fresh()->load('roles');
        });
    }

    private function resolveRole(string $roleName): Role
    {
        try {
            return Role::findByName($roleName, 'web');
        } catch (RoleDoesNotExist) {
            throw ValidationException::withMessages([
                'role' => ['The selected role does not exist.'],
            ]);
        }
    }
}
