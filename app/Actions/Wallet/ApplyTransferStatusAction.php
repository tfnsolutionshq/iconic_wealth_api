<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WithdrawalStatus;
use App\Models\WithdrawalRequest;
use App\Services\PaystackService;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalNotifier;
use App\Services\WithdrawalSettlement;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of final withdrawal states. It always asks Paystack itself, so
 * a webhook is merely a prompt to check and its contents are never trusted.
 */
final class ApplyTransferStatusAction
{
    private const FAILED_STATES = ['failed', 'rejected', 'blocked', 'abandoned'];

    public function __construct(
        private readonly PaystackService $paystack,
        private readonly WithdrawalSettlement $settlement,
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    /**
     * @throws \App\Exceptions\PaymentVerificationFailedException when Paystack cannot be asked
     */
    public function execute(WithdrawalRequest $withdrawal, string $source): WithdrawalRequest
    {
        $reference = WithdrawalRequest::query()->whereKey($withdrawal->getKey())->value('transfer_reference');

        if ($reference === null) {
            return $withdrawal->refresh();
        }

        $transfer = $this->paystack->verifyTransfer((string) $reference);

        [$withdrawal, $event] = DB::transaction(function () use ($withdrawal, $transfer, $source): array {
            $locked = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());

            return [$locked, $this->apply($locked, $transfer, $source)];
        });

        $this->announce($withdrawal, $event);

        return $withdrawal->refresh();
    }

    /**
     * @param  array<string, mixed>|null  $transfer
     * @return string|null  what changed, if anything
     */
    private function apply(WithdrawalRequest $withdrawal, ?array $transfer, string $source): ?string
    {
        $withdrawal->forceFill(['last_verified_at' => now()]);
        $status = $withdrawal->status;

        if ($transfer === null) {
            $grace = (int) config('iconic.withdrawals.not_found_grace_minutes', 30);

            if ($status === WithdrawalStatus::PROCESSING
                && $withdrawal->released_at !== null
                && $withdrawal->released_at->lte(now()->subMinutes($grace))) {
                $this->settlement->returnForRelease($withdrawal, 'Paystack has no record of the transfer.');
                $this->audit->log(null, 'transfer_not_found', $withdrawal, ['source' => $source]);

                return 'returned';
            }

            $withdrawal->save();

            return null;
        }

        if (! $this->matches($withdrawal, $transfer)) {
            return $this->flag($withdrawal, 'The transfer at Paystack does not match this request.', $source);
        }

        $state = strtolower((string) ($transfer['status'] ?? ''));
        $withdrawal->forceFill([
            'gateway_status' => $state,
            'transfer_code' => $transfer['transfer_code'] ?? $withdrawal->transfer_code,
        ]);

        if ($status->isRefunded()) {
            // Refunded here but sent there is money paid twice: a person must act
            if ($state === 'success') {
                return $this->flag($withdrawal, 'Paystack reports success for a refunded withdrawal.', $source);
            }

            $withdrawal->save();

            return null;
        }

        if ($status === WithdrawalStatus::PAID) {
            if ($state === 'reversed') {
                return $this->refund($withdrawal, WithdrawalStatus::REVERSED, $state, $source);
            }

            if (in_array($state, self::FAILED_STATES, true)) {
                return $this->flag($withdrawal, "Paystack reports {$state} for a paid withdrawal.", $source);
            }

            $withdrawal->save();

            return null;
        }

        if ($state === 'success') {
            $this->settlement->markPaid($withdrawal);
            $this->audit->log(null, 'paid', $withdrawal, ['source' => $source]);

            return 'paid';
        }

        if ($state === 'reversed') {
            return $this->refund($withdrawal, WithdrawalStatus::REVERSED, $state, $source);
        }

        if (in_array($state, self::FAILED_STATES, true)) {
            return $this->refund($withdrawal, WithdrawalStatus::FAILED, $state, $source);
        }

        // Still in flight. A transfer exists, so it can no longer be waiting for release
        if ($status === WithdrawalStatus::APPROVED) {
            $withdrawal->forceFill(['status' => WithdrawalStatus::PROCESSING, 'released_at' => now(), 'failure_reason' => null]);
        }

        $withdrawal->save();

        return null;
    }

    private function refund(WithdrawalRequest $withdrawal, WithdrawalStatus $final, string $state, string $source): string
    {
        $this->settlement->refund($withdrawal, $final, ['failure_reason' => "Paystack reported the transfer as {$state}."]);
        $this->audit->log(null, $final->value, $withdrawal, ['source' => $source, 'gateway_status' => $state]);

        return $final->value;
    }

    private function flag(WithdrawalRequest $withdrawal, string $reason, string $source): ?string
    {
        $already = $withdrawal->needs_attention;

        $withdrawal->forceFill(['needs_attention' => true, 'failure_reason' => $reason])->save();

        if ($already) {
            return null;
        }

        $this->audit->log(null, 'flagged', $withdrawal, ['source' => $source, 'error' => $reason]);

        return 'flagged';
    }

    /**
     * @param  array<string, mixed>  $transfer
     */
    private function matches(WithdrawalRequest $withdrawal, array $transfer): bool
    {
        $amount = $transfer['amount'] ?? null;
        $account = $transfer['recipient']['details']['account_number'] ?? null;
        $reference = $transfer['reference'] ?? null;

        return is_numeric($amount)
            && (int) $amount === PaystackService::toSubunit((string) $withdrawal->amount)
            && ($transfer['currency'] ?? null) === 'NGN'
            && ($reference === null || $reference === $withdrawal->transfer_reference)
            && ($account === null || (string) $account === $withdrawal->account_number);
    }

    private function announce(WithdrawalRequest $withdrawal, ?string $event): void
    {
        if ($event === null) {
            return;
        }

        $formatted = $this->notifier->amount($withdrawal);

        match ($event) {
            'paid' => $this->notifier->member($withdrawal, 'withdrawal_paid', 'Withdrawal paid',
                "{$formatted} has been paid to {$withdrawal->bank_name} {$withdrawal->maskedAccountNumber()}."),
            'failed', 'reversed' => $this->notifier->member($withdrawal, 'withdrawal_failed', 'Withdrawal not completed',
                "Your withdrawal of {$formatted} could not be completed. The money is back in your wallet."),
            'returned' => $this->notifier->superAdmins($withdrawal, 'withdrawal_awaiting_release', 'Withdrawal needs releasing again',
                "The transfer of {$formatted} did not reach Paystack and is awaiting release again."),
            'flagged' => $this->notifier->superAdmins($withdrawal, 'withdrawal_flagged', 'Withdrawal needs attention',
                "Check the withdrawal of {$formatted}: {$withdrawal->failure_reason}"),
            default => null,
        };
    }
}
