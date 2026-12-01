<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\WithdrawalException;
use App\Models\PayoutBankAccount;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Support\Roles;

/**
 * The checks a withdrawal must pass. Always read fresh from the database, never
 * from anything the client sent.
 */
final class WithdrawalGuard
{
    /**
     * The account the member's money may be sent to right now.
     */
    public function payableAccount(User $member): PayoutBankAccount
    {
        if (! $member->isActive()) {
            throw WithdrawalException::memberNotActive();
        }

        $holdEndsAt = $member->securityHoldEndsAt();

        if ($holdEndsAt !== null) {
            throw WithdrawalException::securityHold($holdEndsAt);
        }

        $account = PayoutBankAccount::query()
            ->where('user_id', $member->getKey())
            ->where('is_active', true)
            ->first();

        if ($account === null) {
            throw WithdrawalException::noBankAccount();
        }

        return $account;
    }

    /**
     * Whether this person may release this request: a super administrator who is
     * not the member. The one who approved it may also release it.
     */
    public function assertMayRelease(User $releaser, WithdrawalRequest $withdrawal): void
    {
        // Checked by role as well as permission, so granting the permission elsewhere is not enough
        if (! $releaser->hasRole(Roles::SUPER_ADMIN) || ! $releaser->isActive()) {
            throw WithdrawalException::superAdminOnly();
        }

        if ($releaser->getKey() === $withdrawal->member_id) {
            throw WithdrawalException::sameApprover();
        }

        if ($releaser->securityHoldEndsAt() !== null) {
            throw WithdrawalException::releaserSecurityHold();
        }
    }

    /**
     * Everything about the request itself that must still hold before money leaves.
     */
    public function assertPayable(User $releaser, WithdrawalRequest $withdrawal): void
    {
        $member = User::query()->findOrFail($withdrawal->member_id);
        $account = $this->payableAccount($member);

        if ($account->set_by_id === $releaser->getKey()) {
            throw WithdrawalException::sameApprover();
        }

        if ($account->bank_code !== $withdrawal->bank_code
            || $account->account_number !== $withdrawal->account_number
            || $account->account_name !== $withdrawal->account_name) {
            throw WithdrawalException::destinationChanged();
        }

        $entry = $withdrawal->walletTransaction()->first();

        if ($entry === null
            || $entry->type !== WalletTransactionType::WITHDRAWAL
            || $entry->status !== WalletTransactionStatus::PENDING
            || $entry->member_id !== $withdrawal->member_id
            || $entry->balance_after === null
            || bccomp((string) $entry->amount, (string) $withdrawal->amount, 2) !== 0) {
            throw WithdrawalException::ledgerMismatch();
        }
    }

    /**
     * Whether the bank account name carries the member's own names. A warning
     * for the reviewer, since banks format names in different ways.
     */
    public function nameMatches(User $member, string $accountName): bool
    {
        $words = preg_split('/[^a-z]+/', strtolower($accountName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ([$member->first_name, $member->last_name] as $name) {
            if (! in_array(strtolower(trim((string) $name)), $words, true)) {
                return false;
            }
        }

        return true;
    }
}
