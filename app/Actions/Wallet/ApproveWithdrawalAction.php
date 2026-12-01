<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalNotifier;
use Illuminate\Support\Facades\DB;

/**
 * The first step. No money moves here: a super administrator, who may be the
 * same person, must still release the transfer with a one-time code.
 */
final class ApproveWithdrawalAction
{
    public function __construct(
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    public function execute(User $reviewer, WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        $withdrawal = DB::transaction(function () use ($reviewer, $withdrawal): WithdrawalRequest {
            $withdrawal = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());

            if ($withdrawal->status !== WithdrawalStatus::REQUESTED) {
                throw WithdrawalException::invalidStatus($withdrawal->status->value);
            }

            if ($withdrawal->member_id === $reviewer->getKey()) {
                throw WithdrawalException::sameApprover();
            }

            $withdrawal->forceFill([
                'status' => WithdrawalStatus::APPROVED,
                'reviewed_by_id' => $reviewer->getKey(),
                'reviewed_at' => now(),
            ])->save();

            $this->audit->log($reviewer, 'approved', $withdrawal);

            return $withdrawal;
        });

        $formatted = $this->notifier->amount($withdrawal);
        $this->notifier->member(
            $withdrawal,
            'withdrawal_approved',
            'Withdrawal approved',
            "Your withdrawal of {$formatted} has been approved and is awaiting release.",
        );
        $this->notifier->superAdmins(
            $withdrawal,
            'withdrawal_awaiting_release',
            'Withdrawal awaiting release',
            "{$reviewer->full_name} approved a withdrawal of {$formatted}. It is awaiting your release.",
        );

        return $withdrawal;
    }
}
