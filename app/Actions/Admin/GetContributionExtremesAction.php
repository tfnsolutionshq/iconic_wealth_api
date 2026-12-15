<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\SavingsContributionStatus;
use App\Models\SavingsContribution;
use App\Models\User;

/**
 * Finds the members with the highest and lowest total savings
 * (confirmed contributions, net amount) for a given year.
 */
class GetContributionExtremesAction
{
    /**
     * @return array{highest: array{name: string, amount: string}|null, lowest: array{name: string, amount: string}|null}
     */
    public function execute(int $year): array
    {
        $totals = SavingsContribution::query()
            ->join('savings_months', 'savings_months.id', '=', 'savings_contributions.savings_month_id')
            ->where('savings_months.year', $year)
            ->where('savings_contributions.status', SavingsContributionStatus::CONFIRMED->value)
            ->groupBy('savings_contributions.member_id')
            ->selectRaw('savings_contributions.member_id as member_id, SUM(savings_contributions.net_amount) as total');

        $highest = (clone $totals)->orderByDesc('total')->first();
        $lowest = (clone $totals)->orderBy('total')->first();

        return [
            'highest' => $this->present($highest),
            'lowest' => $this->present($lowest),
        ];
    }

    /**
     * @return array{name: string, amount: string}|null
     */
    private function present(?SavingsContribution $row): ?array
    {
        if ($row === null) {
            return null;
        }

        $member = User::query()->find($row->getAttribute('member_id'), ['id', 'first_name', 'last_name']);

        return [
            'name' => $member?->full_name ?? '',
            'amount' => number_format((float) $row->getAttribute('total'), 2, '.', ''),
        ];
    }
}
