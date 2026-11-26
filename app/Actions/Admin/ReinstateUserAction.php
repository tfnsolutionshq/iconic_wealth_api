<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\UserStatus;
use App\Exceptions\UserStatusChangeException;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;

/**
 * Lifts the suspension on a member or a staff (platform) account.
 */
final class ReinstateUserAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, User $target, ?string $reason = null): User
    {
        if ($target->hasRole(Roles::SUPER_ADMIN) && ! $actor->hasRole(Roles::SUPER_ADMIN)) {
            throw new UserStatusChangeException('Only a super administrator can reinstate a super administrator.');
        }

        if ($target->status !== UserStatus::SUSPENDED) {
            throw UserStatusChangeException::invalidState('Only suspended accounts can be reinstated.');
        }

        return DB::transaction(function () use ($actor, $target, $reason): User {
            $previousReason = $target->suspension_reason;

            $target->forceFill([
                'status' => UserStatus::ACTIVE,
                'suspended_by_id' => null,
                'suspended_at' => null,
                'suspension_reason' => null,
            ])->save();

            $this->auditLogger->log(
                actor: $actor,
                action: $target->isStaff() ? 'staff.reinstated' : 'member.reinstated',
                auditable: $target,
                payload: [
                    'previous_suspension_reason' => $previousReason,
                    'reason' => $reason,
                ],
            );

            return $target->fresh();
        });
    }
}
