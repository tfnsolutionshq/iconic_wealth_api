<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Auth\CreateStaffData;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\RoleAssignmentException;
use App\Mail\SystemNotificationMail;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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

        $nameParts = $this->splitName($data->fullName);
        $password  = $this->generatePassword();

        return DB::transaction(function () use ($actor, $data, $role, $nameParts, $password): User {
            $staff = User::query()->create([
                'user_type'         => UserType::STAFF,
                'status'            => UserStatus::ACTIVE,
                'first_name'        => $nameParts['first'],
                'last_name'         => $nameParts['last'],
                'email'             => $data->email,
                'email_verified_at' => now(),
                'password'          => $password,
            ]);

            $staff->assignRole($role);

            $this->auditLogger->log(
                actor: $actor,
                action: 'staff.created',
                auditable: $staff,
                payload: ['role' => $role->name],
            );

            Mail::to($data->email)->send(new SystemNotificationMail(
                recipientName: $data->fullName,
                subjectLine: 'Your Iconic Wealth Hub staff account',
                heading: 'Welcome, '.$nameParts['first'].'!',
                bodyMessage: 'A staff account has been created for you on Iconic Wealth Hub. Use the credentials below to log in.',
                details: [
                    'Email'    => $data->email,
                    'Password' => $password,
                    'Role'     => ucfirst($role->name),
                ],
            ));

            return $staff->fresh()->load('roles');
        });
    }

    /**
     * @return array{first: string, last: string}
     */
    private function splitName(string $fullName): array
    {
        $parts = explode(' ', trim($fullName), 2);

        return [
            'first' => $parts[0],
            'last'  => $parts[1] ?? '',
        ];
    }

    private function generatePassword(): string
    {
        // 12-char password: uppercase + lowercase + digits
        return Str::password(12, letters: true, numbers: true, symbols: false);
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
