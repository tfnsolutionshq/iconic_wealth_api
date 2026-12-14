<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestPayoutStatus;
use App\Http\Resources\Admin\PayoutBatchResource;
use App\Models\InterestConfig;
use App\Models\InterestConfigRange;
use App\Models\SavingsCycle;
use App\Models\User;

/**
 * Assembles the headline figures, approval trail and payout batch of one
 * savings year's interest.
 */
final class BuildInterestYearSummaryAction
{
    /**
     * @return array<string, mixed>
     */
    public function execute(InterestConfig $config): array
    {
        $config->load([
            'createdBy:id,first_name,last_name',
            'submittedBy:id,first_name,last_name',
            'reviewedBy:id,first_name,last_name',
            'ranges',
        ])->loadEntryMetrics()->loadBatchMetrics();

        $isCalculated = $config->calculation_run_at !== null;

        // A reviewer is also recorded on rejection, which is not an approval
        $isApproved = in_array($config->status, [
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        return [
            'interest_config_id' => $config->id,
            'year' => $config->year,
            'status' => $config->status->value,
            'status_label' => $config->status->label(),
            'rate_type' => $config->rate_type ?? 'fixed',
            'rate' => $config->rate === null ? null : (string) $config->rate,
            'ranges' => $config->ranges->map(fn (InterestConfigRange $range): array => [
                'from_amount' => $this->money($range->from_amount),
                'to_amount' => $range->to_amount === null ? null : $this->money($range->to_amount),
                'rate' => (string) $range->rate,
            ])->values()->all(),
            'interest_default_limit' => SavingsCycle::forYear((int) $config->year)?->interest_default_limit,
            ...InterestFormula::settings((int) $config->year),
            'eligible_members' => $isCalculated ? (int) $config->eligible_entries_count : null,
            'forfeited_members' => $isCalculated ? (int) $config->forfeited_entries_count : null,
            'eligible_contributions' => $isCalculated ? $this->money($config->eligible_contributions_sum) : null,
            'total_interest' => $isCalculated ? $this->money($config->eligible_interest_sum) : null,
            'paid_out' => $this->money(
                $config->payouts()->where('status', InterestPayoutStatus::PAID->value)->sum('total_payout')
            ),
            'approval' => [
                'prepared_by' => $this->person($config->submittedBy ?? $config->createdBy),
                'approved_by' => $isApproved ? $this->person($config->reviewedBy) : null,
                'approved_at' => $isApproved ? $config->reviewed_at?->toIso8601String() : null,
            ],
            'payout_batch' => $this->batch($config),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function batch(InterestConfig $config): ?array
    {
        if ((int) $config->payouts_count === 0) {
            return null;
        }

        [$status, $label] = PayoutBatchResource::resolveStatus($config->status, (int) $config->failed_count);

        return [
            'batch_code' => sprintf('PB-%d-12', $config->year),
            'status' => $status,
            'status_label' => $label,
            'members_count' => (int) $config->payouts_count,
            'total_payout' => $this->money($config->total_payout),
            'paid_count' => (int) $config->paid_count,
            'failed_count' => (int) $config->failed_count,
            'pending_count' => (int) $config->pending_count,
        ];
    }

    private function money(mixed $amount): string
    {
        return bcadd((string) ($amount ?? '0'), '0', 2);
    }

    /**
     * @return array{id: string, name: string}|null
     */
    private function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->full_name];
    }
}
