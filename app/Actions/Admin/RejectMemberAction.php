<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Auth\RejectMemberData;
use App\Enums\UserStatus;
use App\Exceptions\RegistrationStepException;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class RejectMemberAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, User $member, RejectMemberData $data): User
    {
        if (! $member->isMember()) {
            throw new RegistrationStepException('The selected user is not a member.');
        }

        if ($member->status !== UserStatus::PENDING_APPROVAL) {
            throw new RegistrationStepException('Only members awaiting approval can be rejected.');
        }

        return DB::transaction(function () use ($actor, $member, $data): User {
            $member->forceFill([
                'status' => UserStatus::REJECTED,
                'rejected_by_id' => $actor->getKey(),
                'rejected_at' => now(),
                'rejection_reason' => $data->reason,
            ])->save();

            $member->tokens()->delete();

            $this->auditLogger->log(
                actor: $actor,
                action: 'member.rejected',
                auditable: $member,
                payload: ['reason' => $data->reason],
            );

            return $member->fresh();
        });
    }
}
