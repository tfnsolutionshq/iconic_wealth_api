<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Models\InterestConfig;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $year = (int) $request->query('year', now()->year);

        $totalMembers = User::members()->count();

        $newThisMonth = User::members()
            ->whereYear('created_at', now()->year)
            ->whereMonth('created_at', now()->month)
            ->count();

        // Members with at least one savings month record in the year (active savers)
        $activeSavers = SavingsMonth::query()
            ->where('year', $year)
            ->whereNotIn('status', [SavingsMonthStatus::DEFAULTED->value])
            ->distinct('member_id')
            ->count('member_id');

        $activeSaversPercent = $totalMembers > 0
            ? round(($activeSavers / $totalMembers) * 100)
            : 0;

        $totalSavings = SavingsContribution::query()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
            ->sum('net_amount');

        $pendingPayments = SavingsContribution::query()
            ->where('status', SavingsContributionStatus::PENDING->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
            ->count();

        // Monthly compliance: for each month 1–11, count members with a savings_month record
        // "paid" = LOCKED, "not paid" = AWAITING_TARGET, OPEN, DEFAULTED
        $monthlyRows = SavingsMonth::query()
            ->where('year', $year)
            ->selectRaw('month, status, COUNT(DISTINCT member_id) as count')
            ->groupBy('month', 'status')
            ->get();

        $monthlyCompliance = [];
        for ($m = 1; $m <= 11; $m++) {
            $paid = $monthlyRows
                ->where('month', $m)
                ->where('status', SavingsMonthStatus::LOCKED->value)
                ->sum('count');

            $notPaid = $monthlyRows
                ->where('month', $m)
                ->whereIn('status', [
                    SavingsMonthStatus::AWAITING_TARGET->value,
                    SavingsMonthStatus::OPEN->value,
                    SavingsMonthStatus::DEFAULTED->value,
                ])
                ->sum('count');

            $monthlyCompliance[] = [
                'month' => $m,
                'paid' => (int) $paid,
                'not_paid' => (int) $notPaid,
            ];
        }

        $interestConfig = InterestConfig::query()
            ->where('year', $year)
            ->first();

        $eligible = null;
        $forfeited = null;

        if ($interestConfig !== null && $interestConfig->calculation_run_at !== null) {
            $eligible = $interestConfig->entries()
                ->whereIn('status', [InterestEntryStatus::ELIGIBLE->value, InterestEntryStatus::EXCEPTION->value])
                ->count();

            $forfeited = $interestConfig->entries()
                ->where('status', InterestEntryStatus::FORFEITED->value)
                ->count();
        }

        return $this->successResponse(
            data: [
                'year' => $year,
                'total_members' => $totalMembers,
                'new_this_month' => $newThisMonth,
                'active_savers' => $activeSavers,
                'active_savers_percent' => $activeSaversPercent,
                'total_savings' => number_format((float) $totalSavings, 2, '.', ''),
                'pending_payments' => $pendingPayments,
                'monthly_compliance' => $monthlyCompliance,
                'interest_eligibility' => [
                    'eligible' => $eligible,
                    'forfeited' => $forfeited,
                ],
            ],
            message: 'Dashboard data retrieved successfully.'
        );
    }
}
