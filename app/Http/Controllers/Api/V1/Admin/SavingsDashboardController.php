<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Http\Controllers\Controller;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\SavingsCycle;
use App\Support\Permissions;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SavingsDashboardController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $this->authorize(Permissions::SAVINGS_VIEW_ANY);

        $year = (int) $request->query('year', now()->year);

        // Current cycle month (1–11), null if outside cycle
        $now = now();
        $currentMonth = SavingsCycle::isSavingMonth((int) $now->month) ? (int) $now->month : null;

        // ── Summary ──────────────────────────────────────────────────────────

        $totalSaved = SavingsMonth::query()
            ->where('year', $year)
            ->join('savings_contributions', function ($join): void {
                $join->on('savings_contributions.savings_month_id', '=', 'savings_months.id')
                    ->where('savings_contributions.status', SavingsContributionStatus::CONFIRMED->value);
            })
            ->sum('savings_contributions.net_amount');

        $memberCount = SavingsMonth::query()
            ->where('year', $year)
            ->distinct('member_id')
            ->count('member_id');

        // Per-member status for the current month (or last saving month if outside cycle)
        $focusMonth = $currentMonth ?? SavingsCycle::LAST_MONTH;

        $currentMonthRows = SavingsMonth::query()
            ->where('year', $year)
            ->where('month', $focusMonth)
            ->get(['member_id', 'status', 'lock_type']);

        $upToDate = $currentMonthRows->whereIn('status', [
            SavingsMonthStatus::OPEN->value,
            SavingsMonthStatus::AWAITING_TARGET->value,
        ])->count();

        $lockedEarly = $currentMonthRows
            ->where('status', SavingsMonthStatus::LOCKED->value)
            ->where('lock_type', SavingsLockType::MANUAL->value)
            ->count();

        $behind = $currentMonthRows
            ->where('status', SavingsMonthStatus::DEFAULTED->value)
            ->count();

        // ── Monthly chart ────────────────────────────────────────────────────

        $monthlyRows = SavingsMonth::query()
            ->where('year', $year)
            ->selectRaw('month, status, COUNT(DISTINCT member_id) as cnt')
            ->groupBy('month', 'status')
            ->get();

        $monthlyChart = [];
        for ($m = 1; $m <= 11; $m++) {
            $rows = $monthlyRows->where('month', $m);

            $monthlyChart[] = [
                'month' => $m,
                'up_to_date' => (int) $rows->whereIn('status', [
                    SavingsMonthStatus::OPEN->value,
                    SavingsMonthStatus::AWAITING_TARGET->value,
                ])->sum('cnt'),
                'paid' => (int) $rows->where('status', SavingsMonthStatus::LOCKED->value)->sum('cnt'),
                'late' => (int) $rows->where('status', SavingsMonthStatus::DEFAULTED->value)->sum('cnt'),
                'missed' => 0, // reserved for future logic
            ];
        }

        // ── Member table ─────────────────────────────────────────────────────

        $search = $request->query('search');
        // Accepted values: up_to_date | due | late | missed
        $statusFilter = $request->query('status');

        // Map filter to the savings_months statuses for the focus month
        $filterStatuses = match ($statusFilter) {
            'up_to_date' => [SavingsMonthStatus::LOCKED->value],
            'due'        => [SavingsMonthStatus::OPEN->value, SavingsMonthStatus::AWAITING_TARGET->value],
            'late'       => [SavingsMonthStatus::DEFAULTED->value],
            default      => null,
        };

        $members = User::query()
            ->members()
            ->active()
            ->when($search, function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(fn ($q) => $q
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('member_id', 'like', $like)
                );
            })
            ->when($statusFilter === 'missed', function ($q) use ($year, $focusMonth): void {
                // Members with NO savings_month record for the focus month
                $q->whereDoesntHave('savingsMonths', fn ($q) => $q
                    ->where('year', $year)
                    ->where('month', $focusMonth)
                );
            })
            ->when($filterStatuses, function ($q) use ($year, $focusMonth, $filterStatuses): void {
                $q->whereHas('savingsMonths', fn ($q) => $q
                    ->where('year', $year)
                    ->where('month', $focusMonth)
                    ->whereIn('status', $filterStatuses)
                );
            })
            ->with([
                'savingsMonths' => fn ($q) => $q->where('year', $year),
            ])
            ->get(['id', 'member_id', 'first_name', 'last_name']);

        $memberTable = $members->map(function (User $member) use ($focusMonth): array {
            $months = $member->savingsMonths;

            $monthsSaved = $months->filter(
                fn ($sm) => $sm->status === SavingsMonthStatus::LOCKED
            )->count();

            $totalSavedForMember = $months->sum(fn ($sm) => (float) $sm->savedAmount());

            $monthlyTarget = $months->whereNotNull('target_amount')->first()?->target_amount;

            $currentMonthRecord = $months->firstWhere('month', $focusMonth);

            // Derive a UI-friendly status key
            $focusStatus = match (true) {
                $currentMonthRecord === null => 'missed',
                $currentMonthRecord->status === SavingsMonthStatus::LOCKED => 'up_to_date',
                $currentMonthRecord->status === SavingsMonthStatus::DEFAULTED => 'late',
                default => 'due',
            };

            return [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->full_name,
                'monthly_target' => $monthlyTarget ? (float) $monthlyTarget : null,
                'months_saved' => $monthsSaved,
                'total_months' => SavingsCycle::LAST_MONTH,
                'total_saved' => round($totalSavedForMember, 2),
                'focus_month_status' => $focusStatus,
                'interest_eligible' => null,
            ];
        });

        return $this->successResponse(
            data: [
                'year' => $year,
                'focus_month' => $focusMonth,
                'summary' => [
                    'total_saved' => round((float) $totalSaved, 2),
                    'member_count' => $memberCount,
                    'up_to_date' => $upToDate,
                    'locked_early' => $lockedEarly,
                    'behind' => $behind,
                ],
                'monthly_chart' => $monthlyChart,
                'members' => $memberTable,
            ],
            message: 'Savings dashboard data retrieved successfully.'
        );
    }
}
