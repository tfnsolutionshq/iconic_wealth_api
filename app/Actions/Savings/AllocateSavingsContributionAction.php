<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsContribution;
use App\Services\AuditLogger;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use Illuminate\Support\Facades\DB;

/**
 * Settles a confirmed savings contribution onto its target savings month.
 *
 * - Normal months remain open after payment so members can make additional
 *   installments; they are only locked manually (once >= global minimum) or by
 *   the 5th-of-next-month auto-lock job.
 * - Catch-up months are one-time payments (>= global minimum): the entire net
 *   amount is credited to that catch-up month and the month is locked
 *   immediately upon confirmation so the next payment advances to the next month.
 */
final class AllocateSavingsContributionAction
{
    public function __construct(
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(SavingsContribution $contribution): SavingsContribution
    {
        return DB::transaction(function () use ($contribution): SavingsContribution {
            /** @var SavingsContribution $contribution */
            $contribution = SavingsContribution::query()
                ->lockForUpdate()
                ->findOrFail($contribution->getKey());

            $contribution->forceFill([
                'status' => SavingsContributionStatus::CONFIRMED,
                'confirmed_at' => now(),
            ])->save();

            $member = $contribution->member;
            $month = $contribution->savingsMonth;

            if ($month !== null && $member !== null) {
                $isCatchUp = $this->periods->isCatchUpMonth($member, (int) $month->year, (int) $month->month);
                $globalMinimum = $this->settings->minimumPerPayment();

                if ($isCatchUp && $month->minimumMet($globalMinimum)) {
                    $month->forceFill([
                        'status' => SavingsMonthStatus::LOCKED,
                        'lock_type' => SavingsLockType::AUTO,
                        'locked_at' => now(),
                    ])->save();

                    $this->auditLogger->log($member, 'savings.month.catch_up_locked', $month, [
                        'period' => $month->period,
                        'reference' => $contribution->reference,
                        'saved_amount' => $month->savedAmount(),
                    ]);
                }
            }

            return $contribution->fresh(['savingsMonth']);
        });
    }
}
