<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Auth\SuspendUserData;
use App\Enums\UserStatus;
use App\Exceptions\UserStatusChangeException;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;

/**
 * Suspends a member or a staff (platform) account.
 */
final class SuspendUserAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, User $target, SuspendUserData $data): User
    {
        if ($actor->is($target)) {
            throw new UserStatusChangeException('You cannot suspend your own account.');
        }

        if ($target->hasRole(Roles::SUPER_ADMIN) && ! $actor->hasRole(Roles::SUPER_ADMIN)) {
            throw new UserStatusChangeException('Only a super administrator can suspend a super administrator.');
        }

        if ($target->status !== UserStatus::ACTIVE) {
            throw UserStatusChangeException::invalidState('Only active accounts can be suspended.');
        }

        return DB::transaction(function () use ($actor, $target, $data): User {
            $target->forceFill([
                'status' => UserStatus::SUSPENDED,
                'suspended_by_id' => $actor->getKey(),
                'suspended_at' => now(),
                'suspension_reason' => $data->reason,
            ])->save();

            $target->tokens()->delete();

            $this->auditLogger->log(
                actor: $actor,
                action: $target->isStaff() ? 'staff.suspended' : 'member.suspended',
                auditable: $target,
                payload: ['reason' => $data->reason],
            );

            return $target->fresh();
        });
    }
}
