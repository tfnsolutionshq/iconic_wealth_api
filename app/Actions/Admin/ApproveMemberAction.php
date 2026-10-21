<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\UserStatus;
use App\Exceptions\RegistrationStepException;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MemberIdGenerator;
use Illuminate\Support\Facades\DB;

final class ApproveMemberAction
{
    public function __construct(
        private readonly MemberIdGenerator $memberIds,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, User $member): User
    {
        if (! $member->isMember()) {
            throw new RegistrationStepException('The selected user is not a member.');
        }

        if ($member->status !== UserStatus::PENDING_APPROVAL) {
            throw new RegistrationStepException('Only members awaiting approval can be approved.');
        }

        return DB::transaction(function () use ($actor, $member): User {
            $member->forceFill([
                'member_id' => $member->member_id ?: $this->memberIds->generate(),
                'status' => UserStatus::ACTIVE,
                'approved_by_id' => $actor->getKey(),
                'approved_at' => now(),
                'rejected_by_id' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'suspended_by_id' => null,
                'suspended_at' => null,
                'suspension_reason' => null,
            ])->save();

            $this->auditLogger->log(
                actor: $actor,
                action: 'member.approved',
                auditable: $member,
                payload: ['member_id' => $member->member_id],
            );

            return $member->fresh();
        });
    }
}
