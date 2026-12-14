<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\InterestConfigRange;
use App\Models\InterestEntry;
use App\Models\SavingsCycle as SavingsCycleModel;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SavingsPeriodResolver;
use App\Support\SavingsCycle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Evaluates member eligibility, calculates proportional pool shares and interest,
 * and builds consistent Stage 3 / Stage 4 summary metrics.
 */
final class CalculateInterestAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly SavingsPeriodResolver $periods,
    ) {}

    /**
     * @return Collection<int, InterestEntry>
     */
    public function execute(User $actor, InterestConfig $interestConfig): Collection
    {
        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'Calculation cannot be run on a locked configuration.');

        $interestConfig->load('ranges');

        return DB::transaction(function () use ($interestConfig, $actor): Collection {
            $interestConfig->entries()->delete();

            $members = $this->resolveMembers($interestConfig);
            $eligibleContributionsTotal = '0.00';
            $memberRows = [];

            foreach ($members as $member) {
                $eval = $this->evaluateMember($member, (int) $interestConfig->year);
                $isForfeited = $eval['forfeiture_reason'] !== null;

                if (! $isForfeited) {
                    $eligibleContributionsTotal = bcadd($eligibleContributionsTotal, $eval['interest_contributions'], 2);
                }

                $memberRows[] = [
                    'member'            => $member,
                    'contributions'     => $eval['contributions'],
                    'interest_contributions' => $eval['interest_contributions'],
                    'amount_months'     => $eval['amount_months'],
                    'forfeiture_type'   => $eval['forfeiture_type'],
                    'forfeiture_reason' => $eval['forfeiture_reason'],
                ];
            }

            $entries = collect();

            foreach ($memberRows as $row) {
                $isForfeited = $row['forfeiture_reason'] !== null;

                $sharePercent = (! $isForfeited && bccomp($eligibleContributionsTotal, '0.00', 2) > 0)
                    ? bcmul(bcdiv($row['interest_contributions'], $eligibleContributionsTotal, 8), '100', 4)
                    : '0.0000';

                $appliedRate = InterestRangeHelper::resolveRateForAmount($row['interest_contributions'], $interestConfig);

                $rawInterest = InterestFormula::interest($row['amount_months'], $appliedRate, (int) $interestConfig->year);

                $interest = $isForfeited ? '0.00' : $this->applyRounding($rawInterest, $interestConfig->rounding);

                $entry = InterestEntry::create([
                    'interest_config_id'  => $interestConfig->id,
                    'member_id'           => $row['member']->id,
                    'total_contributions' => $row['contributions'],
                    'interest_contributions' => $row['interest_contributions'],
                    'amount_months'       => $row['amount_months'],
                    'share_percent'       => $sharePercent,
                    'applied_rate'        => $appliedRate,
                    'interest_amount'     => $interest,
                    'status'              => $isForfeited ? InterestEntryStatus::FORFEITED : InterestEntryStatus::ELIGIBLE,
                    'forfeiture_type'     => $row['forfeiture_type'],
                    'forfeiture_reason'   => $row['forfeiture_reason'],
                ]);

                $entries->push($entry);
            }

            $interestConfig->update(['calculation_run_at' => now()]);

            $this->auditLogger->log($actor, 'interest.calculation.run', $interestConfig, [
                'members_count'          => $entries->count(),
                'eligible_count'         => $entries->where('status', InterestEntryStatus::ELIGIBLE)->count(),
                'forfeited_count'        => $entries->where('status', InterestEntryStatus::FORFEITED)->count(),
                'eligible_contributions' => $eligibleContributionsTotal,
            ]);

            return $entries;
        });
    }

    /**
     * Recomputes share_percent across all eligible and exception-granted entries
     * whenever an entry is promoted via an exception grant.
     */
    public function recalculatePoolShares(InterestConfig $config): void
    {
        $entries = $config->entries()->get();

        $eligiblePoolTotal = '0.00';
        foreach ($entries as $entry) {
            if ($this->countsAsEligible($entry)) {
                $eligiblePoolTotal = bcadd($eligiblePoolTotal, $entry->interestBase(), 2);
            }
        }

        foreach ($entries as $entry) {
            $share = ($this->countsAsEligible($entry) && bccomp($eligiblePoolTotal, '0.00', 2) > 0)
                ? bcmul(bcdiv($entry->interestBase(), $eligiblePoolTotal, 8), '100', 4)
                : '0.0000';

            if ((string) $entry->share_percent !== $share) {
                $entry->update(['share_percent' => $share]);
            }
        }
    }

    /**
     * Builds a unified calculation summary used by calculate(), entries(), and grantException().
     *
     * @param  Collection<int, InterestEntry>|null  $entries
     * @return array<string, mixed>
     */
    public function buildSummary(InterestConfig $config, ?Collection $entries = null): array
    {
        $config->loadMissing('ranges');
        $entries ??= $config->entries()->get();

        $eligibleEntries = $entries->filter(fn (InterestEntry $e): bool => $this->countsAsEligible($e));
        $forfeitedEntries = $entries->filter(fn (InterestEntry $e): bool => $e->status === InterestEntryStatus::FORFEITED);

        $eligibleContributions = '0.00';
        $totalInterest = '0.00';

        foreach ($eligibleEntries as $entry) {
            $eligibleContributions = bcadd($eligibleContributions, (string) $entry->total_contributions, 2);
            $totalInterest = bcadd($totalInterest, (string) $entry->interest_amount, 2);
        }

        $lateForfeited = $forfeitedEntries->where('forfeiture_type', 'late')->count();
        $missedForfeited = $forfeitedEntries->where('forfeiture_type', 'missed')->count();

        return [
            'period'                 => $config->savings_start->toDateString().' – '.$config->savings_end->toDateString(),
            'rate_type'              => $config->rate_type ?? 'fixed',
            'rate'                   => $config->rate !== null ? (float) $config->rate : null,
            'ranges'                 => $config->ranges->map(fn (InterestConfigRange $r): array => [
                'from_amount' => (float) $r->from_amount,
                'to_amount'   => $r->to_amount !== null ? (float) $r->to_amount : null,
                'rate'        => (float) $r->rate,
            ])->values()->all(),
            'applies_to'             => $config->applies_to,
            'eligible'               => $eligibleEntries->count(),
            'forfeited'              => $forfeitedEntries->count(),
            'late_forfeited'         => $lateForfeited,
            'missed_forfeited'       => $missedForfeited,
            'eligible_contributions' => (float) $eligibleContributions,
            'total_interest'         => (float) $totalInterest,
        ];
    }

    public function applyRounding(string $amount, string $rounding): string
    {
        if ($rounding === 'kobo') {
            return $this->roundHalfUp($amount, 2);
        }

        if ($rounding === 'round_down_naira') {
            return bcadd($amount, '0', 0).'.00';
        }

        // 'naira' or 'nearest_naira'
        return $this->roundHalfUp($amount, 0).'.00';
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveMembers(InterestConfig $config): Collection
    {
        $query = User::query()
            ->members()
            ->active()
            ->whereHas('savingsMonths', fn ($q) => $q->where('year', $config->year));

        if ($config->applies_to === 'selected') {
            $selectedIds = $config->selectedMembers()->pluck('users.id');
            $query->whereIn('id', $selectedIds);
        }

        return $query->get();
    }

    /**
     * Sums all confirmed contributions for the year and classifies missed vs. late forfeitures.
     * Defaulted and late months forfeit only once their number reaches the year's
     * default limit; a year without a limit never forfeits for them.
     *
     * @return array{contributions: string, interest_contributions: string, amount_months: string, forfeiture_type: ?string, forfeiture_reason: ?string}
     */
    public function evaluateMember(User $member, int $year): array
    {
        $months = SavingsMonth::query()
            ->where('member_id', $member->id)
            ->where('year', $year)
            ->orderBy('month')
            ->with(['contributions' => fn ($q) => $q->where('status', SavingsContributionStatus::CONFIRMED->value)])
            ->get();

        // Anything confirmed up to the moment the member first got in sync was
        // catch-up, so only payments after that can be late
        $syncedAt = $this->periods->syncedAt($member);
        $limit = SavingsCycleModel::forYear($year)?->interest_default_limit;

        $lastMonth = InterestFormula::settings($year)['interest_last_month'];

        $total = '0.00';
        $interestTotal = '0.00';
        $amountMonths = '0.00';
        $missedMonths = [];
        $lateMonths = [];

        foreach ($months as $month) {
            $monthSaved = '0.00';
            $hasLateContribution = false;
            $deadlineEnd = SavingsCycle::deadline((int) $month->year, (int) $month->month)->endOfDay();

            foreach ($month->contributions as $contribution) {
                $monthSaved = bcadd($monthSaved, (string) $contribution->net_amount, 2);

                $held = InterestFormula::monthsHeld((int) $month->year, (int) $month->month, $contribution->confirmed_at, $lastMonth);
                if ($held > 0) {
                    $interestTotal = bcadd($interestTotal, (string) $contribution->net_amount, 2);
                }

                $amountMonths = bcadd($amountMonths, bcmul((string) $contribution->net_amount, (string) $held, 2), 2);

                if ($syncedAt !== null
                    && $contribution->confirmed_at !== null
                    && $contribution->confirmed_at->gt($deadlineEnd)
                    && $contribution->confirmed_at->gt($syncedAt)) {
                    $hasLateContribution = true;
                }
            }

            $total = bcadd($total, $monthSaved, 2);

            if ($month->status === SavingsMonthStatus::DEFAULTED && bccomp($monthSaved, '0.00', 2) === 0) {
                $missedMonths[] = (int) $month->month;
            } elseif ($month->status === SavingsMonthStatus::DEFAULTED || $hasLateContribution) {
                $lateMonths[] = (int) $month->month;
            }
        }

        if ($limit !== null && count($missedMonths) + count($lateMonths) >= $limit) {
            $reasons = [];

            if ($missedMonths !== []) {
                $reasons[] = 'Missed '.$this->formatMonthList($missedMonths);
            }

            if ($lateMonths !== []) {
                $reasons[] = ($reasons === [] ? 'Paid ' : 'paid ').$this->formatMonthList($lateMonths).' after the '
                    .SavingsCycle::deadline($year, $lateMonths[0])->format('jS');
            }

            return [
                'contributions'     => $total,
                'interest_contributions' => $interestTotal,
                'amount_months'     => $amountMonths,
                'forfeiture_type'   => $missedMonths !== [] ? 'missed' : 'late',
                'forfeiture_reason' => implode('; ', $reasons),
            ];
        }

        return [
            'contributions'     => $total,
            'interest_contributions' => $interestTotal,
            'amount_months'     => $amountMonths,
            'forfeiture_type'   => null,
            'forfeiture_reason' => null,
        ];
    }

    /**
     * @param  list<int>  $monthNumbers
     */
    private function formatMonthList(array $monthNumbers): string
    {
        $names = array_map(fn (int $m): string => SavingsCycle::monthName($m), $monthNumbers);
        $count = count($names);

        if ($count === 1) {
            return $names[0];
        }

        if ($count === 2) {
            return $names[0].' and '.$names[1];
        }

        // Summarize consecutive spans of 3+ months cleanly (e.g. "June to August")
        if ($monthNumbers === range($monthNumbers[0], $monthNumbers[$count - 1])) {
            return $names[0].' to '.$names[$count - 1];
        }

        $last = array_pop($names);

        return implode(', ', $names).' and '.$last;
    }

    private function countsAsEligible(InterestEntry $entry): bool
    {
        return in_array($entry->status, [InterestEntryStatus::ELIGIBLE, InterestEntryStatus::EXCEPTION], true);
    }

    private function roundHalfUp(string $amount, int $precision): string
    {
        $normalized = bcadd($amount, '0', $precision + 4);
        $isNegative = str_starts_with($normalized, '-');
        $unsigned = ltrim($normalized, '-');
        [$integerPart, $fractionPart] = array_pad(explode('.', $unsigned, 2), 2, '0');

        $roundingDigit = $fractionPart[$precision] ?? '0';
        $base = $precision > 0
            ? $integerPart.'.'.substr(str_pad($fractionPart, $precision, '0'), 0, $precision)
            : $integerPart;

        if ((int) $roundingDigit >= 5) {
            $step = $precision > 0
                ? '0.'.str_repeat('0', $precision - 1).'1'
                : '1';
            $base = bcadd($base, $step, $precision);
        } else {
            $base = bcadd($base, '0', $precision);
        }

        return $isNegative && bccomp($base, '0', $precision) > 0 ? '-'.$base : $base;
    }
}
