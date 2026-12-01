<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WithdrawalStatus;
use App\Exceptions\PaymentVerificationFailedException;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\PaystackService;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalGuard;
use App\Services\WithdrawalNotifier;
use App\Services\WithdrawalSettlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * The release step, which sends the money.
 *
 * The request is marked processing and committed before Paystack is called, so
 * no second release can start. Each withdrawal has one transfer reference for
 * its whole life, so Paystack itself refuses a second transfer. When the
 * outcome is unclear the funds stay held until Paystack says what happened.
 */
final class ReleaseWithdrawalAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly ApplyTransferStatusAction $applyStatus,
        private readonly WithdrawalGuard $guard,
        private readonly WithdrawalSettlement $settlement,
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    public function execute(User $releaser, WithdrawalRequest $withdrawal, string $code): WithdrawalRequest
    {
        $releaser = User::query()->findOrFail($releaser->getKey());
        $withdrawal = WithdrawalRequest::query()->findOrFail($withdrawal->getKey());

        $this->assertApproved($withdrawal);
        $this->guard->assertMayRelease($releaser, $withdrawal);

        // Checked before the code is spent, so a top-up does not cost a new code
        if ($this->paystack->availableBalance() < PaystackService::toSubunit((string) $withdrawal->amount)) {
            throw WithdrawalException::insufficientGatewayBalance();
        }

        $withdrawal = $this->claim($releaser, $withdrawal, $code);
        $withdrawal = $this->send($releaser, $withdrawal);

        if ($withdrawal->status === WithdrawalStatus::PROCESSING) {
            $this->notifier->member(
                $withdrawal,
                'withdrawal_processing',
                'Withdrawal on its way',
                "Your withdrawal of {$this->notifier->amount($withdrawal)} is being sent to {$withdrawal->bank_name} {$withdrawal->maskedAccountNumber()}.",
            );
        }

        return $withdrawal;
    }

    /**
     * Verifies the code and takes ownership of the payment under a row lock.
     */
    private function claim(User $releaser, WithdrawalRequest $withdrawal, string $code): WithdrawalRequest
    {
        $result = DB::transaction(function () use ($releaser, $withdrawal, $code): WithdrawalRequest|WithdrawalException {
            $withdrawal = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());

            $this->assertApproved($withdrawal);
            $this->guard->assertMayRelease($releaser, $withdrawal);
            $this->guard->assertPayable($releaser, $withdrawal);

            // Returned rather than thrown, so that counting the attempt is committed
            $failure = $this->checkCode($releaser, $withdrawal, $code);

            if ($failure !== null) {
                $this->audit->log($releaser, 'release_code_failed', $withdrawal, ['error' => $failure->errorCode()]);

                return $failure;
            }

            $withdrawal->forceFill([
                'status' => WithdrawalStatus::PROCESSING,
                'released_by_id' => $releaser->getKey(),
                'released_at' => now(),
                'transfer_reference' => 'iwh-wd-'.str_replace('-', '', (string) $withdrawal->getKey()),
                'gateway_status' => null,
                'failure_reason' => null,
                'release_code_hash' => null,
                'release_code_expires_at' => null,
            ])->save();

            $this->audit->log($releaser, 'released', $withdrawal);

            return $withdrawal;
        });

        if ($result instanceof WithdrawalException) {
            throw $result;
        }

        return $result;
    }

    private function checkCode(User $releaser, WithdrawalRequest $withdrawal, string $code): ?WithdrawalException
    {
        if ($withdrawal->release_code_hash === null || $withdrawal->release_code_user_id !== $releaser->getKey()) {
            return WithdrawalException::invalidCode();
        }

        if ($withdrawal->release_code_expires_at === null || $withdrawal->release_code_expires_at->isPast()) {
            $withdrawal->forceFill(['release_code_hash' => null])->save();

            return WithdrawalException::expiredCode();
        }

        if (Hash::check($code, $withdrawal->release_code_hash)) {
            return null;
        }

        $attempts = $withdrawal->release_code_attempts + 1;
        $exhausted = $attempts >= (int) config('iconic.verification.max_attempts', 5);

        $withdrawal->forceFill([
            'release_code_attempts' => $attempts,
            'release_code_hash' => $exhausted ? null : $withdrawal->release_code_hash,
        ])->save();

        return $exhausted ? WithdrawalException::tooManyAttempts() : WithdrawalException::invalidCode();
    }

    private function send(User $releaser, WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        try {
            $recipient = $this->paystack->createTransferRecipient(
                $withdrawal->account_name,
                $withdrawal->account_number,
                $withdrawal->bank_code,
            );
        } catch (Throwable $exception) {
            // No transfer has been requested yet, so it is certain no money left
            $this->giveBack($releaser, $withdrawal, $exception->getMessage());

            throw WithdrawalException::transferRefused($exception->getMessage());
        }

        $withdrawal->forceFill(['recipient_code' => $recipient])->save();

        $result = $this->paystack->initiateTransfer(
            (string) $withdrawal->transfer_reference,
            (string) $withdrawal->amount,
            $recipient,
            'Wallet withdrawal '.$withdrawal->walletTransaction()->value('reference'),
        );

        if ($result['outcome'] === 'accepted') {
            $state = (string) ($result['data']['status'] ?? 'pending');

            // Never overwrite a final state a fast webhook may already have written
            WithdrawalRequest::query()
                ->whereKey($withdrawal->getKey())
                ->where('status', WithdrawalStatus::PROCESSING->value)
                ->update([
                    'transfer_code' => $result['data']['transfer_code'] ?? null,
                    'gateway_status' => $state,
                ]);

            return in_array($state, ['pending', 'otp', 'received'], true)
                ? $withdrawal->refresh()
                : $this->verifyQuietly($withdrawal);
        }

        if ($result['outcome'] === 'refused') {
            // A refusal can also mean "already sent", so ask before giving the request back
            try {
                $existing = $this->paystack->verifyTransfer((string) $withdrawal->transfer_reference);
            } catch (PaymentVerificationFailedException) {
                return $withdrawal->refresh();
            }

            if ($existing === null) {
                $this->giveBack($releaser, $withdrawal, $result['message']);

                throw WithdrawalException::transferRefused($result['message']);
            }

            return $this->verifyQuietly($withdrawal);
        }

        $this->audit->log($releaser, 'outcome_unknown', $withdrawal, ['error' => $result['message']]);

        return $withdrawal->refresh();
    }

    /**
     * The transfer is already with Paystack, so a failed check must not look
     * like a failed release; the scheduled reconciliation will try again.
     */
    private function verifyQuietly(WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        try {
            return $this->applyStatus->execute($withdrawal, 'release');
        } catch (PaymentVerificationFailedException) {
            return $withdrawal->refresh();
        }
    }

    private function giveBack(User $releaser, WithdrawalRequest $withdrawal, string $reason): void
    {
        DB::transaction(function () use ($releaser, $withdrawal, $reason): void {
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());

            if ($locked->status === WithdrawalStatus::PROCESSING) {
                $this->settlement->returnForRelease($locked, $reason);
                $this->audit->log($releaser, 'transfer_refused', $locked, ['error' => $reason]);
            }
        });
    }

    private function assertApproved(WithdrawalRequest $withdrawal): void
    {
        if ($withdrawal->status !== WithdrawalStatus::APPROVED) {
            throw WithdrawalException::invalidStatus($withdrawal->status->value);
        }
    }
}
