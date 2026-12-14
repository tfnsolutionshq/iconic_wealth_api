<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InterestEntryStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;

/**
 * A member's interest standing for a year: the calculated entry when the
 * calculation has run, otherwise a provisional verdict from the configured
 * criteria.
 */
final class InterestEligibilityResolver
{
    /**
     * @param  InterestConfig|null  $config  with `selectedMembers` and `ranges`
     * @return array{status: string, label: string, reason: ?string}
     */
    public function resolve(
        ?InterestConfig $config,
        ?InterestEntry $entry,
        string $memberId,
        int $year,
        string $totalSaved,
        ?string $defaultedReason,
        ?string $interestSavings = null,
    ): array {
        if ($config === null) {
            return [
                'status' => 'not_configured',
                'label' => 'Not Configured',
                'reason' => 'No interest configuration set for '.$year,
            ];
        }

        if ($config->calculation_run_at !== null) {
            if ($entry === null) {
                return $this->verdict(false, 'Not included in calculation');
            }

            return $this->verdict(
                in_array($entry->status, [InterestEntryStatus::ELIGIBLE, InterestEntryStatus::EXCEPTION], true),
                $entry->forfeiture_reason
            );
        }

        return $this->provisional($config, $memberId, $year, $totalSaved, $defaultedReason, $interestSavings);
    }

    /**
     * The verdict from the criteria alone, ignoring any calculated entry. With no
     * configuration yet, only the savings criteria can be applied.
     *
     * @param  InterestConfig|null  $config  with `selectedMembers` and `ranges`
     * @return array{status: string, label: string, reason: ?string}
     */
    public function provisional(
        ?InterestConfig $config,
        string $memberId,
        int $year,
        string $totalSaved,
        ?string $defaultedReason,
        ?string $interestSavings = null,
    ): array {
        // Criteria A: Admin selected specific members (applies_to: selected)
        if ($config?->applies_to === 'selected' && ! $config->selectedMembers->contains('id', $memberId)) {
            return $this->verdict(false, 'Not in selected members list');
        }

        // Criteria B: Member must have confirmed contributions
        if (bccomp($totalSaved, '0', 2) <= 0) {
            return $this->verdict(false, 'No confirmed savings in '.$year);
        }

        // Criteria C: Range minimum threshold (if rate_type === 'range')
        if ($config?->rate_type === 'range' && $config->ranges->isNotEmpty()) {
            $lowestFrom = (string) $config->ranges->min('from_amount');

            if (bccomp($interestSavings ?? $totalSaved, $lowestFrom, 2) < 0) {
                return $this->verdict(false, 'Savings below minimum tier threshold of ₦'.number_format((float) $lowestFrom, 2));
            }
        }

        // Criteria D: the year's default limit was reached
        if ($defaultedReason !== null) {
            return $this->verdict(false, $defaultedReason);
        }

        return $this->verdict(true, null);
    }

    /**
     * @return array{status: string, label: string, reason: ?string}
     */
    private function verdict(bool $eligible, ?string $reason): array
    {
        return [
            'status' => $eligible ? 'eligible' : 'forfeited',
            'label' => $eligible ? 'Eligible' : 'Forfeited',
            'reason' => $reason,
        ];
    }
}
