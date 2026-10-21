<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Auth\SuspendMemberData;
use App\Enums\UserStatus;
use App\Exceptions\RegistrationStepException;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class SuspendMemberAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, User $member, SuspendMemberData $data): User
    {
        if (! $member->isMember()) {
            throw new RegistrationStepException('The selected user is not a member.');
        }

        if ($member->status !== UserStatus::ACTIVE) {
            throw new RegistrationStepException('Only active members can be suspended.');
        }

        return DB::transaction(function () use ($actor, $member, $data): User {
            $member->forceFill([
                'status' => UserStatus::SUSPENDED,
                'suspended_by_id' => $actor->getKey(),
                'suspended_at' => now(),
                'suspension_reason' => $data->reason,
            ])->save();

            $member->tokens()->delete();

            $this->auditLogger->log(
                actor: $actor,
                action: 'member.suspended',
                auditable: $member,
                payload: ['reason' => $data->reason],
            );

            return $member->fresh();
        });
    }
}
