<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Enums\SavingsRule;
use App\Models\InterestConfig;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\SavingsCycle;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class GeneratePlatformReportAction
{
    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function execute(array $filters): array
    {
        $year = isset($filters['year']) ? (int) $filters['year'] : (int) now()->year;
        $monthNumber = $this->resolveMonthNumber($filters['month'] ?? null);
        $monthName = SavingsCycle::monthName($monthNumber);
        $eligibilityFilter = $filters['eligibility'] ?? 'all';
        $search = $filters['search'] ?? null;
        $perPage = isset($filters['per_page']) ? (int) $filters['per_page'] : 15;
        $page = isset($filters['page']) ? (int) $filters['page'] : 1;

        $totalActiveMembers = User::query()
            ->members()
            ->active()
            ->whereHas('savingsMonths', fn ($q) => $q->where('year', $year))
            ->count();

        // 1. Monthly Compliance (Who has paid for the selected month)
        $paidMembersCount = SavingsMonth::query()
            ->where('year', $year)
            ->where('month', $monthNumber)
            ->where('status', SavingsMonthStatus::LOCKED->value)
            ->distinct('member_id')
            ->count('member_id');

        $notPaidMembersCount = max(0, $totalActiveMembers - $paidMembersCount);
        $complianceRate = $totalActiveMembers > 0
            ? round(($paidMembersCount / $totalActiveMembers) * 100, 1)
            : 0.0;

        // 2. Collections (Totals collected per month & year)
        $collectionsYear = SavingsContribution::query()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
            ->sum('net_amount');

        $collectionsMonth = SavingsContribution::query()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year)->where('month', $monthNumber))
            ->sum('net_amount');

        // 3. Platform Charges (Charges collected per payment & year)
        $chargesYear = SavingsContribution::query()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
            ->sum('platform_charge');

        $chargesMonth = SavingsContribution::query()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year)->where('month', $monthNumber))
            ->sum('platform_charge');

        // 4. Interest Config & Criteria (Check admin's config and calculation for the year)
        $interestConfig = InterestConfig::query()
            ->where('year', $year)
            ->with(['selectedMembers:id', 'ranges'])
            ->first();

        $hasConfig = $interestConfig !== null;
        $hasCalculatedInterest = $hasConfig && $interestConfig->calculation_run_at !== null;

        // Fetch members with savings months in the requested year
        $membersQuery = User::query()
            ->members()
            ->active()
            ->whereHas('savingsMonths', fn ($q) => $q->where('year', $year))
            ->with([
                'savingsMonths' => fn ($q) => $q->where('year', $year)
                    ->with(['contributions' => fn ($cq) => $cq->where('status', SavingsContributionStatus::CONFIRMED->value)]),
            ])
            ->when($search, function ($q) use ($search): void {
                $like = '%' . $search . '%';
                $q->where(function ($sub) use ($like): void {
                    $sub->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('member_id', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->orderBy('first_name')
            ->orderBy('last_name');

        $allMembers = $membersQuery->get();

        // If calculated interest exists, load entries mapped by member_id
        $interestEntriesMap = $hasCalculatedInterest
            ? $interestConfig->entries()->get()->keyBy('member_id')
            : collect();

        $selectedMemberIds = ($hasConfig && $interestConfig->applies_to === 'selected')
            ? $interestConfig->selectedMembers->pluck('id')->all()
            : [];

        // Global eligibility counters
        $globalEligibleCount = 0;
        $globalForfeitedCount = 0;

        // Transform members and compute metrics
        $memberRows = $allMembers->map(function (User $member) use (
            $year,
            $monthNumber,
            $monthName,
            $hasConfig,
            $interestConfig,
            $hasCalculatedInterest,
            $interestEntriesMap,
            $selectedMemberIds,
            &$globalEligibleCount,
            &$globalForfeitedCount
        ): array {
            $months = $member->savingsMonths;

            // Months saved (status LOCKED or has confirmed savings)
            $monthsSaved = $months->where('status', SavingsMonthStatus::LOCKED->value)->count();
            $totalMonths = SavingsCycle::LAST_MONTH;

            // Total saved across the year
            $totalSaved = '0.00';
            $defaultedReason = null;

            foreach ($months as $m) {
                $monthContributions = $m->contributions->sum(fn ($c) => (float) $c->net_amount);
                $totalSaved = bcadd($totalSaved, (string) $monthContributions, 2);

                if ($m->status === SavingsMonthStatus::DEFAULTED && $monthContributions == 0) {
                    $defaultedReason = $m->monthName() . ' closed with nothing saved';
                }
            }

            // Month status for the selected filter month
            $focusMonthRecord = $months->firstWhere('month', $monthNumber);
            $monthStatus = match (true) {
                $focusMonthRecord === null => 'Open',
                $focusMonthRecord->status === SavingsMonthStatus::LOCKED => 'Paid',
                $focusMonthRecord->status === SavingsMonthStatus::DEFAULTED => 'Defaulted',
                default => 'Open',
            };

            // Interest eligibility resolution based on admin's config and criteria
            if (! $hasConfig) {
                $interestLabel = 'Not Configured';
                $interestStatus = 'not_configured';
                $forfeitureReason = 'No interest configuration set for ' . $year;
            } elseif ($hasCalculatedInterest) {
                $entry = $interestEntriesMap->get($member->id);
                if ($entry !== null) {
                    $isEligible = in_array($entry->status, [InterestEntryStatus::ELIGIBLE, InterestEntryStatus::EXCEPTION], true);
                    $interestLabel = $isEligible ? 'Eligible' : 'Forfeited';
                    $interestStatus = $isEligible ? 'eligible' : 'forfeited';
                    $forfeitureReason = $entry->forfeiture_reason;
                } else {
                    $interestLabel = 'Forfeited';
                    $interestStatus = 'forfeited';
                    $forfeitureReason = 'Not included in calculation';
                }
            } else {
                // Evaluate against admin's configured criteria
                $isEligible = true;
                $forfeitureReason = null;

                // Criteria A: Admin selected specific members (applies_to: selected)
                if ($interestConfig->applies_to === 'selected' && ! in_array($member->id, $selectedMemberIds, true)) {
                    $isEligible = false;
                    $forfeitureReason = 'Not in selected members list';
                }

                // Criteria B: Member must have confirmed contributions
                if ($isEligible && bccomp($totalSaved, '0', 2) <= 0) {
                    $isEligible = false;
                    $forfeitureReason = 'No confirmed savings in ' . $year;
                }

                // Criteria C: Range minimum threshold (if rate_type === 'range')
                if ($isEligible && $interestConfig->rate_type === 'range' && $interestConfig->ranges->isNotEmpty()) {
                    $lowestFrom = (string) $interestConfig->ranges->min('from_amount');
                    if (bccomp($totalSaved, $lowestFrom, 2) < 0) {
                        $isEligible = false;
                        $forfeitureReason = 'Savings below minimum tier threshold of ₦' . number_format((float) $lowestFrom, 2);
                    }
                }

                // Criteria D: Proportional basis rule
                if ($isEligible && $interestConfig->proportional_basis && $defaultedReason !== null) {
                    $isEligible = false;
                    $forfeitureReason = $defaultedReason;
                }

                $interestLabel = $isEligible ? 'Eligible' : 'Forfeited';
                $interestStatus = $isEligible ? 'eligible' : 'forfeited';
            }

            if ($interestStatus === 'eligible') {
                $globalEligibleCount++;
            } elseif ($interestStatus === 'forfeited') {
                $globalForfeitedCount++;
            }

            return [
                'id'                    => $member->id,
                'member'                => $member->full_name,
                'member_id'             => $member->member_id,
                'months_saved'          => $monthsSaved,
                'total_months'          => $totalMonths,
                'months_saved_label'    => "{$monthsSaved} of {$totalMonths}",
                'total_saved'           => (float) $totalSaved,
                'total_saved_formatted' => '₦' . number_format((float) $totalSaved, 2),
                'month_status'          => $monthStatus,
                'interest'              => $interestLabel,
                'interest_status'       => $interestStatus,
                'forfeiture_reason'     => $forfeitureReason,
            ];
        });

        // Filter by eligibility if requested
        $filteredRows = match ($eligibilityFilter) {
            'eligible'  => $memberRows->filter(fn ($row) => $row['interest_status'] === 'eligible')->values(),
            'forfeited' => $memberRows->filter(fn ($row) => $row['interest_status'] === 'forfeited')->values(),
            default     => $memberRows->values(),
        };

        // Paginate filtered results manually
        $totalItems = $filteredRows->count();
        $slice = $filteredRows->slice(($page - 1) * $perPage, $perPage)->values();

        $paginator = new LengthAwarePaginator(
            $slice,
            $totalItems,
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );

        return [
            'summary' => [
                'monthly_compliance' => [
                    'month'           => $monthNumber,
                    'month_name'      => $monthName,
                    'paid'            => $paidMembersCount,
                    'not_paid'        => $notPaidMembersCount,
                    'total_members'   => $totalActiveMembers,
                    'compliance_rate' => $complianceRate,
                ],
                'collections' => [
                    'year_total'  => round((float) $collectionsYear, 2),
                    'month_total' => round((float) $collectionsMonth, 2),
                    'currency'    => 'NGN',
                ],
                'interest_eligibility' => [
                    'eligible'  => $hasConfig ? $globalEligibleCount : null,
                    'forfeited' => $hasConfig ? $globalForfeitedCount : null,
                    'total'     => $hasConfig ? ($globalEligibleCount + $globalForfeitedCount) : 0,
                ],
                'platform_charges' => [
                    'year_total'  => round((float) $chargesYear, 2),
                    'month_total' => round((float) $chargesMonth, 2),
                    'currency'    => 'NGN',
                ],
            ],
            'filters' => [
                'year'        => $year,
                'month'       => $monthNumber,
                'month_name'  => $monthName,
                'eligibility' => $eligibilityFilter,
                'search'      => $search,
            ],
            'members' => $slice->all(),
            'meta'    => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'last_page'    => $paginator->lastPage(),
                'total'        => $paginator->total(),
            ],
        ];
    }

    private function resolveMonthNumber(mixed $month): int
    {
        if (is_numeric($month)) {
            $m = (int) $month;
            return ($m >= 1 && $m <= 12) ? $m : 9;
        }

        if (is_string($month) && !empty($month)) {
            $normalized = ucfirst(strtolower(trim($month)));
            $index = array_search($normalized, SavingsRule::MONTHS, true);
            if ($index !== false) {
                return $index + 1;
            }
        }

        // Default to current saving month (or September if not in cycle, or 11)
        $currentMonth = (int) now()->month;
        return SavingsCycle::isSavingMonth($currentMonth) ? $currentMonth : 9;
    }
}

