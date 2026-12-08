<?php

declare(strict_types=1);

namespace App\Actions\Savings\BankTransfer;

use App\Enums\BankTransferStatus;
use App\Enums\SavingsContributionStatus;
use App\Exceptions\BankTransferException;
use App\Models\BankTransferPayment;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a transfer the member has not yet said they paid. The code stays on
 * record so it is never issued again.
 */
final class CancelBankTransferAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $member, string $paymentId): BankTransferPayment
    {
        return DB::transaction(function () use ($member, $paymentId): BankTransferPayment {
            $payment = BankTransferPayment::query()
                ->where('member_id', $member->getKey())
                ->lockForUpdate()
                ->find($paymentId);

            if ($payment === null) {
                throw BankTransferException::notFound();
            }

            if ($payment->status === BankTransferStatus::CANCELLED) {
                return $payment->load('contribution.savingsMonth');
            }

            if ($payment->status !== BankTransferStatus::PENDING) {
                throw BankTransferException::invalidStatus('cancelled', $payment->status->label());
            }

            return $this->close($payment, $member, 'cancelled_by_member');
        });
    }

    /**
     * Closes an un-submitted transfer and fails its pending contribution
     * quietly (no "payment failed" notice: the member chose this).
     * Call inside a transaction with the payment row locked.
     */
    public function close(BankTransferPayment $payment, ?User $actor, string $reason): BankTransferPayment
    {
        $payment->forceFill(['status' => BankTransferStatus::CANCELLED])->save();

        $contribution = $payment->contribution()->lockForUpdate()->first();

        if ($contribution !== null && $contribution->status === SavingsContributionStatus::PENDING) {
            $contribution->forceFill([
                'status' => SavingsContributionStatus::FAILED,
                'failure_reason' => $reason,
            ])->save();
        }

        $this->auditLogger->log($actor, 'savings.bank_transfer.cancelled', $payment, [
            'reference' => $contribution?->reference,
            'narration_code' => $payment->narration_code,
            'amount' => (string) $payment->amount,
            'reason' => $reason,
            'member_id' => $payment->member_id,
        ]);

        return $payment->load('contribution.savingsMonth');
    }
}
