<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalNotifier;
use App\Services\WithdrawalSettlement;
use Illuminate\Support\Facades\DB;

final class CancelWithdrawalAction
{
    public function __construct(
        private readonly WithdrawalSettlement $settlement,
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    public function execute(User $member, WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        $withdrawal = DB::transaction(function () use ($member, $withdrawal): WithdrawalRequest {
            // Scoped to the owner, so nobody can cancel someone else's request
            $withdrawal = WithdrawalRequest::query()
                ->where('member_id', $member->getKey())
                ->lockForUpdate()
                ->findOrFail($withdrawal->getKey());

            if ($withdrawal->status !== WithdrawalStatus::REQUESTED) {
                throw WithdrawalException::invalidStatus($withdrawal->status->value);
            }

            $this->settlement->refund($withdrawal, WithdrawalStatus::CANCELLED);
            $this->audit->log($member, 'cancelled', $withdrawal);

            return $withdrawal;
        });

        $this->notifier->member(
            $withdrawal,
            'withdrawal_cancelled',
            'Withdrawal cancelled',
            "You cancelled your withdrawal of {$this->notifier->amount($withdrawal)}. The money is back in your wallet.",
        );

        return $withdrawal;
    }
}
