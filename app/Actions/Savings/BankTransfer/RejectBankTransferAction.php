<?php

declare(strict_types=1);

namespace App\Actions\Savings\BankTransfer;

use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Enums\BankTransferStatus;
use App\Exceptions\BankTransferException;
use App\Models\BankTransferPayment;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * An admin could not match the transfer. The contribution fails (the member is
 * told) and the member can start again with a new code.
 */
final class RejectBankTransferAction
{
    public function __construct(
        private readonly ConfirmSavingsContributionAction $confirm,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $admin, string $paymentId, string $reason): BankTransferPayment
    {
        return DB::transaction(function () use ($admin, $paymentId, $reason): BankTransferPayment {
            $payment = BankTransferPayment::query()->lockForUpdate()->find($paymentId);

            if ($payment === null) {
                throw BankTransferException::notFound();
            }

            if ($payment->status === BankTransferStatus::REJECTED) {
                return $payment->load(['contribution.savingsMonth', 'member', 'reviewedBy']);
            }

            if (! $payment->status->isReviewable()) {
                throw BankTransferException::invalidStatus('rejected', $payment->status->label());
            }

            $contribution = $this->confirm->fail($payment->contribution, null, ApproveBankTransferAction::SOURCE);
            $contribution->forceFill(['failure_reason' => $reason])->save();

            $payment->forceFill([
                'status' => BankTransferStatus::REJECTED,
                'rejection_reason' => $reason,
                'reviewed_by_id' => $admin->getKey(),
                'reviewed_at' => now(),
            ])->save();

            $this->auditLogger->log($admin, 'savings.bank_transfer.rejected', $payment, [
                'reference' => $contribution->reference,
                'narration_code' => $payment->narration_code,
                'amount' => (string) $payment->amount,
                'reason' => $reason,
                'member_id' => $payment->member_id,
            ]);

            return $payment->load(['contribution.savingsMonth', 'member', 'reviewedBy']);
        });
    }
}
