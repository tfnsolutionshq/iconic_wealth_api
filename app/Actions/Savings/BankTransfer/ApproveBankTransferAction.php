<?php

declare(strict_types=1);

namespace App\Actions\Savings\BankTransfer;

use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Enums\BankTransferStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\BankTransferException;
use App\Models\BankTransferPayment;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SavingsSettings;
use Illuminate\Support\Facades\DB;

/**
 * An admin confirms the money reached the company account.
 *
 * The contribution is then counted exactly as a Paystack confirmation counts
 * it. It is dated from the moment the member said they paid (not from the
 * approval), so a late approval never changes which month it falls in or how a
 * catch-up payment is split.
 */
final class ApproveBankTransferAction
{
    public const SOURCE = 'bank_transfer';

    public function __construct(
        private readonly ConfirmSavingsContributionAction $confirm,
        private readonly SavingsSettings $settings,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $admin, string $paymentId): BankTransferPayment
    {
        return DB::transaction(function () use ($admin, $paymentId): BankTransferPayment {
            $payment = BankTransferPayment::query()->lockForUpdate()->find($paymentId);

            if ($payment === null) {
                throw BankTransferException::notFound();
            }

            // Approving twice never counts the money twice
            if ($payment->status === BankTransferStatus::PAID) {
                return $payment->load(['contribution.savingsMonth', 'member', 'reviewedBy']);
            }

            if (! $payment->status->isReviewable()) {
                throw BankTransferException::invalidStatus('approved', $payment->status->label());
            }

            $contribution = $this->confirm->confirm(
                $payment->contribution,
                $payment->narration_code,
                self::SOURCE,
                $payment->marked_paid_at,
            );

            if ($contribution->status !== SavingsContributionStatus::CONFIRMED) {
                throw BankTransferException::contributionNotPending();
            }

            $this->reinstateMonth($admin, $payment, $contribution->savingsMonth);

            $payment->forceFill([
                'status' => BankTransferStatus::PAID,
                'reviewed_by_id' => $admin->getKey(),
                'reviewed_at' => now(),
            ])->save();

            $this->auditLogger->log($admin, 'savings.bank_transfer.approved', $payment, [
                'reference' => $contribution->reference,
                'narration_code' => $payment->narration_code,
                'amount' => (string) $payment->amount,
                'net_amount' => (string) $contribution->net_amount,
                'marked_paid_at' => $payment->marked_paid_at?->toIso8601String(),
                'member_id' => $payment->member_id,
            ]);

            return $payment->load(['contribution.savingsMonth', 'member', 'reviewedBy']);
        });
    }

    /**
     * A month closed as defaulted while the member's on-time payment waited for
     * approval is reopened to locked once the money is counted.
     */
    private function reinstateMonth(User $admin, BankTransferPayment $payment, ?SavingsMonth $month): void
    {
        if (
            $month === null
            || $payment->marked_paid_at === null
            || $month->status !== SavingsMonthStatus::DEFAULTED
            || $month->lock_type !== SavingsLockType::AUTO
            || ! $payment->marked_paid_at->lt($month->deadline())
            || ! $month->minimumMet($this->settings->minimumPerPayment((int) $month->year))
        ) {
            return;
        }

        $month->forceFill([
            'status' => SavingsMonthStatus::LOCKED,
            'lock_type' => SavingsLockType::AUTO,
            'locked_at' => now(),
        ])->save();

        $this->auditLogger->log($admin, 'savings.month.reinstated', $month, [
            'period' => $month->period,
            'reference' => $payment->contribution?->reference,
            'saved_amount' => $month->savedAmount(),
        ]);
    }
}
