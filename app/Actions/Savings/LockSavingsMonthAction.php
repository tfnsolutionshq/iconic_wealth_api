<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\SavingsMonthNotLockableException;
use App\Exceptions\SavingsMonthNotFoundException;
use App\Exceptions\SavingsTargetNotMetException;
use App\Exceptions\SavingsTargetRequiredException;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;

/**
 * Closes one of the member's savings months early.
 *
 * A month can only be locked once its target has been reached; a month whose
 * deadline passes without the target met is closed automatically as defaulted
 * instead.
 */
final class LockSavingsMonthAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $member, SavingsMonth $month): SavingsMonth
    {
        if ($month->member_id !== $member->getKey()) {
            throw new SavingsMonthNotFoundException();
        }

        if ($month->status->isTerminal()) {
            throw new SavingsMonthNotLockableException();
        }

        if ($month->target_amount === null) {
            throw new SavingsTargetRequiredException();
        }

        if (! $month->targetMet()) {
            throw new SavingsTargetNotMetException((string) $month->target_amount, $month->savedAmount());
        }

        $month->forceFill([
            'status' => SavingsMonthStatus::LOCKED,
            'lock_type' => SavingsLockType::MANUAL,
            'locked_at' => now(),
        ])->save();

        $this->auditLogger->log($member, 'savings.month.locked', $month, [
            'period' => $month->period,
            'target_amount' => (string) $month->target_amount,
            'saved_amount' => $month->savedAmount(),
        ]);

        return $month->refresh();
    }
}
