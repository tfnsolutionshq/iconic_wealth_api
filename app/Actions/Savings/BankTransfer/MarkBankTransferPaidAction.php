<?php

declare(strict_types=1);

namespace App\Actions\Savings\BankTransfer;

use App\Enums\BankTransferStatus;
use App\Enums\SavingsContributionStatus;
use App\Exceptions\BankTransferException;
use App\Models\BankTransferPayment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BankTransferNotifier;
use Illuminate\Support\Facades\DB;

/**
 * The member says they have made the transfer. The moment they say so is kept:
 * it is the date their payment counts from, whenever an admin gets to approve.
 */
final class MarkBankTransferPaidAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly BankTransferNotifier $notifier,
    ) {
    }

    public function execute(User $member, string $paymentId): BankTransferPayment
    {
        $notify = false;

        $payment = DB::transaction(function () use ($member, $paymentId, &$notify): BankTransferPayment {
            $payment = BankTransferPayment::query()
                ->where('member_id', $member->getKey())
                ->lockForUpdate()
                ->find($paymentId);

            if ($payment === null) {
                throw BankTransferException::notFound();
            }

            // Tapping twice, or after approval, changes nothing
            if (in_array($payment->status, [BankTransferStatus::AWAITING_APPROVAL, BankTransferStatus::PAID], true)) {
                return $payment->load('contribution.savingsMonth');
            }

            if ($payment->status !== BankTransferStatus::PENDING) {
                throw BankTransferException::invalidStatus('marked as paid', $payment->status->label());
            }

            $contribution = $payment->contribution;

            if ($contribution === null || $contribution->status !== SavingsContributionStatus::PENDING) {
                throw BankTransferException::contributionNotPending();
            }

            $payment->forceFill([
                'status' => BankTransferStatus::AWAITING_APPROVAL,
                'marked_paid_at' => now(),
            ])->save();

            $this->auditLogger->log($member, 'savings.bank_transfer.submitted', $payment, [
                'reference' => $contribution->reference,
                'narration_code' => $payment->narration_code,
                'amount' => (string) $payment->amount,
                'member_id' => $payment->member_id,
            ]);

            $notify = true;

            return $payment->load('contribution.savingsMonth');
        });

        if ($notify) {
            $this->notifier->awaitingApproval($payment);
        }

        return $payment;
    }
}
