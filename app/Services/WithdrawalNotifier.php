<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Support\Permissions;
use App\Support\Roles;

/**
 * Withdrawal notices. Call only after the money change is committed: a failed
 * email is reported and swallowed so it can never undo or block a payment.
 */
final class WithdrawalNotifier
{
    public function __construct(
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function member(WithdrawalRequest $withdrawal, string $event, string $title, string $message): void
    {
        rescue(function () use ($withdrawal, $event, $title, $message): void {
            if ($withdrawal->member !== null) {
                $this->send($withdrawal->member, $withdrawal, $event, $title, $message);
            }
        });
    }

    public function reviewers(WithdrawalRequest $withdrawal, string $event, string $title, string $message): void
    {
        $this->staff(
            $withdrawal,
            $event,
            $title,
            $message,
            fn (User $user): bool => $user->can(Permissions::WALLET_MANAGE_WITHDRAWALS),
        );
    }

    public function superAdmins(WithdrawalRequest $withdrawal, string $event, string $title, string $message): void
    {
        $this->staff($withdrawal, $event, $title, $message, fn (User $user): bool => $user->hasRole(Roles::SUPER_ADMIN));
    }

    public function amount(WithdrawalRequest $withdrawal): string
    {
        return InAppNotifier::formatNaira((string) $withdrawal->amount);
    }

    /**
     * @param  callable(User): bool  $wants
     */
    private function staff(WithdrawalRequest $withdrawal, string $event, string $title, string $message, callable $wants): void
    {
        rescue(function () use ($withdrawal, $event, $title, $message, $wants): void {
            foreach (User::query()->staff()->active()->get()->filter($wants) as $user) {
                rescue(fn () => $this->send($user, $withdrawal, $event, $title, $message));
            }
        });
    }

    private function send(User $recipient, WithdrawalRequest $withdrawal, string $event, string $title, string $message): void
    {
        $this->notifier->notify(
            recipient: $recipient,
            event: $event,
            category: 'wallet',
            title: $title,
            message: $message,
            data: ['withdrawal_request_id' => $withdrawal->getKey(), 'amount' => (string) $withdrawal->amount],
        );
    }
}
