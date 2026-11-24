<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\UserStatus;
use App\Exceptions\RegistrationStepException;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\MemberIdGenerator;
use Illuminate\Support\Facades\DB;

final class ApproveMemberAction
{
    public function __construct(
        private readonly MemberIdGenerator $memberIds,
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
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
            $cycleId = $this->resolveCycleId($member);

            $member->forceFill([
                'member_id'        => $member->member_id ?: $this->memberIds->generate(),
                'status'           => UserStatus::ACTIVE,
                'approved_by_id'   => $actor->getKey(),
                'approved_at'      => now(),
                'savings_cycle_id' => $cycleId,
                'rejected_by_id'   => null,
                'rejected_at'      => null,
                'rejection_reason' => null,
                'suspended_by_id'  => null,
                'suspended_at'     => null,
                'suspension_reason' => null,
            ])->save();

            $this->auditLogger->log(
                actor: $actor,
                action: 'member.approved',
                auditable: $member,
                payload: [
                    'member_id'       => $member->member_id,
                    'savings_cycle_id' => $cycleId,
                ],
            );

            $fresh = $member->fresh();

            $this->notifier->notify(
                recipient: $fresh,
                event: 'member_approved',
                category: 'account',
                title: 'Membership approved',
                message: 'Your Iconic Wealth Hub account has been approved. You can now start saving.',
                data: ['member_id' => $fresh->member_id],
            );

            return $fresh;
        });
    }

    /**
     * Determine which savings cycle to assign the member to.
     *
     * Uses the member's registration date (created_at), not the approval
     * timestamp, so a member who registered before the cutoff is never
     * pushed to the next batch just because admin approval was delayed.
     *
     * - Registered on or before the current cycle's cutoff month → current cycle.
     * - Registered after the cutoff → next cycle (if it exists), otherwise null
     *   (member will be assigned when the next cycle is created).
     */
    private function resolveCycleId(User $member): ?string
    {
        $registrationMonth = (int) $member->created_at->format('n');
        $registrationYear  = (int) $member->created_at->format('Y');

        $currentCycle = SavingsCycle::forYear($registrationYear);

        if ($currentCycle === null) {
            // No cycle configured for the registration year — assign to next available cycle
            $next = SavingsCycle::nextAfter($registrationYear);

            return $next?->getKey();
        }

        if ($registrationMonth <= $currentCycle->cutoffMonthNumber()) {
            return $currentCycle->getKey();
        }

        // Registered after cutoff — assign to next cycle if it exists
        $next = SavingsCycle::nextAfter($registrationYear);

        return $next?->getKey();
    }
}
