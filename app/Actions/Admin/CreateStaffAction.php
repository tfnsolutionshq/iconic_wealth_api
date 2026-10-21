<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Auth\CreateStaffData;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\RoleAssignmentException;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

final class CreateStaffAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, CreateStaffData $data): User
    {
        $role = $this->resolveRole($data->role);

        if ($role->name === Roles::SUPER_ADMIN && ! $actor->hasRole(Roles::SUPER_ADMIN)) {
            throw new RoleAssignmentException('Only a super administrator can create another super administrator.');
        }

        return DB::transaction(function () use ($actor, $data, $role): User {
            $staff = User::query()->create([
                'user_type' => UserType::STAFF,
                'status' => UserStatus::ACTIVE,
                'first_name' => $data->firstName,
                'last_name' => $data->lastName,
                'email' => $data->email,
                'phone' => $data->phone,
                'email_verified_at' => now(),
                'password' => $data->password,
            ]);

            $staff->assignRole($role);

            $this->auditLogger->log(
                actor: $actor,
                action: 'staff.created',
                auditable: $staff,
                payload: ['role' => $role->name],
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
