<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\PaystackService;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalNotifier;
use App\Services\WithdrawalSettlement;
use Illuminate\Support\Facades\DB;

final class RejectWithdrawalAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly ApplyTransferStatusAction $applyStatus,
        private readonly WithdrawalSettlement $settlement,
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    public function execute(User $admin, WithdrawalRequest $withdrawal, ?string $reason = null): WithdrawalRequest
    {
        $withdrawal = WithdrawalRequest::query()->findOrFail($withdrawal->getKey());

        // A release was attempted before: refunding is only safe if Paystack never got it
        if ($withdrawal->status === WithdrawalStatus::APPROVED
            && $withdrawal->transfer_reference !== null
            && $this->paystack->verifyTransfer($withdrawal->transfer_reference) !== null) {
            $this->applyStatus->execute($withdrawal, 'reject');

            throw WithdrawalException::transferExists();
        }

        $withdrawal = DB::transaction(function () use ($admin, $withdrawal, $reason): WithdrawalRequest {
            $withdrawal = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());

            if (! in_array($withdrawal->status, [WithdrawalStatus::REQUESTED, WithdrawalStatus::APPROVED], true)) {
                throw WithdrawalException::invalidStatus($withdrawal->status->value);
            }

            if ($withdrawal->member_id === $admin->getKey()) {
                throw WithdrawalException::sameApprover();
            }

            $this->settlement->refund($withdrawal, WithdrawalStatus::REJECTED, [
                'rejection_reason' => $reason,
                'reviewed_by_id' => $withdrawal->reviewed_by_id ?? $admin->getKey(),
                'reviewed_at' => $withdrawal->reviewed_at ?? now(),
            ]);

            $this->audit->log($admin, 'rejected', $withdrawal, ['reason' => $reason]);

            return $withdrawal;
        });

        $suffix = $reason ? " Reason: {$reason}" : '';
        $this->notifier->member(
            $withdrawal,
            'withdrawal_rejected',
            'Withdrawal rejected',
            "Your withdrawal request for {$this->notifier->amount($withdrawal)} was rejected and the money is back in your wallet.{$suffix}",
        );

        return $withdrawal;
    }
}
