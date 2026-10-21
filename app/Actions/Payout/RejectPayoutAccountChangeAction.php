<?php

declare(strict_types=1);

namespace App\Actions\Payout;

use App\Enums\PayoutAccountChangeStatus;
use App\Exceptions\InvalidPayoutAccountChangeRequestStatusException;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use App\Services\AuditLogger;

final class RejectPayoutAccountChangeAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(
        User $admin,
        PayoutBankAccountChangeRequest $changeRequest,
        string $reason
    ): PayoutBankAccountChangeRequest {
        if (! $changeRequest->isPending()) {
            throw new InvalidPayoutAccountChangeRequestStatusException($changeRequest->status->value);
        }

        $changeRequest->forceFill([
            'status' => PayoutAccountChangeStatus::REJECTED,
            'reviewed_by_id' => $admin->id,
            'reviewed_at' => now(),
            'decision_reason' => $reason,
        ])->save();

        $this->auditLogger->log($admin, 'payout_account.change_rejected', $changeRequest, [
            'member_id' => $changeRequest->user_id,
            'change_request_id' => $changeRequest->id,
            'rejection_reason' => $reason,
        ]);

        return $changeRequest;
    }
}
