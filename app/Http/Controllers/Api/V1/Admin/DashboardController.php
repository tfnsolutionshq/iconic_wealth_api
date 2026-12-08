<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InterestConfig;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Permissions;
use App\Support\SavingsCycle;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $now  = now();
        $year = (int) $request->query('year', $now->year);

        // ── Members ──────────────────────────────────────────────────────────

        $totalMembers = User::members()->count();

        $newThisMonth = User::members()
            ->whereYear('created_at', $now->year)
            ->whereMonth('created_at', $now->month)
            ->count();

        $activeSavers = SavingsMonth::query()
            ->where('year', $year)
            ->whereNotIn('status', [SavingsMonthStatus::DEFAULTED->value])
            ->distinct('member_id')
            ->count('member_id');

        $activeSaversPercent = $totalMembers > 0
            ? round(($activeSavers / $totalMembers) * 100)
            : 0;

        // ── Total savings (Super Admin + Admin only) ──────────────────────────

        $canSeeTotalSavings = $request->user()?->can(Permissions::TRANSACTIONS_VIEW_ANY) ?? false;

        $totalSavings = $canSeeTotalSavings
            ? SavingsContribution::query()
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
                ->sum('net_amount')
            : null;

        // ── Pending payments ──────────────────────────────────────────────────

        $pendingPayments = SavingsContribution::query()
            ->excludingUnsubmittedTransfers()
            ->where('status', SavingsContributionStatus::PENDING->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
            ->count();

        // ── Current month compliance ──────────────────────────────────────────
        // "Current month" = the active saving month right now.
        // If we're past the 5th, the current month is still open for contributions
        // until the 5th of next month, so we use the actual calendar month
        // (capped at LAST_MONTH since December is payout month).

        $currentMonth = SavingsCycle::isSavingMonth((int) $now->month)
            ? (int) $now->month
            : null;

        $complianceData = null;

        if ($currentMonth !== null) {
            $deadline = SavingsCycle::deadline($year, $currentMonth);

            $paid = SavingsMonth::query()
                ->where('year', $year)
                ->where('month', $currentMonth)
                ->where('status', SavingsMonthStatus::LOCKED->value)
                ->distinct('member_id')
                ->count('member_id');

            $notPaid = $activeSavers - $paid;

            $complianceData = [
                'month'       => $currentMonth,
                'month_name'  => SavingsCycle::monthName($currentMonth),
                'due_date'    => $deadline->toDateString(),
                'paid'        => $paid,
                'not_paid'    => max(0, $notPaid),
                'of'          => $activeSavers,
            ];
        }

        // ── Monthly compliance chart ──────────────────────────────────────────

        $monthlyRows = SavingsMonth::query()
            ->where('year', $year)
            ->selectRaw('month, status, COUNT(DISTINCT member_id) as count')
            ->groupBy('month', 'status')
            ->get();

        $monthlyCompliance = [];
        for ($m = 1; $m <= SavingsCycle::LAST_MONTH; $m++) {
            $rows = $monthlyRows->where('month', $m);

            $monthlyCompliance[] = [
                'month'     => $m,
                'month_name' => SavingsCycle::monthName($m),
                'paid'      => (int) $rows->where('status', SavingsMonthStatus::LOCKED->value)->sum('count'),
                'not_paid'  => (int) $rows->whereIn('status', [
                    SavingsMonthStatus::AWAITING_TARGET->value,
                    SavingsMonthStatus::OPEN->value,
                    SavingsMonthStatus::DEFAULTED->value,
                ])->sum('count'),
            ];
        }

        // ── Interest eligibility ──────────────────────────────────────────────

        $interestConfig = InterestConfig::query()->where('year', $year)->first();

        $eligible  = null;
        $forfeited = null;
        $latePayments = 0;
        $missedMonths = 0;

        if ($interestConfig !== null && $interestConfig->calculation_run_at !== null) {
            $eligible = $interestConfig->entries()
                ->whereIn('status', [InterestEntryStatus::ELIGIBLE->value, InterestEntryStatus::EXCEPTION->value])
                ->count();

            $forfeited = $interestConfig->entries()
                ->where('status', InterestEntryStatus::FORFEITED->value)
                ->count();
        }

        // Late payments = DEFAULTED savings months in the year
        $latePayments = SavingsMonth::query()
            ->where('year', $year)
            ->where('status', SavingsMonthStatus::DEFAULTED->value)
            ->count();

        // Missed months = active members with no savings_month record for any month
        $missedMonths = User::members()
            ->active()
            ->whereDoesntHave('savingsMonths', fn ($q) => $q->where('year', $year))
            ->count();

        // ── Interest config summary ───────────────────────────────────────────

        $interestSummary = [
            'status'       => $interestConfig?->status?->value ?? null,
            'status_label' => $interestConfig?->status?->label() ?? 'Not started',
            'rate'         => $interestConfig?->rate ? (float) $interestConfig->rate : null,
            'id'           => $interestConfig?->id,
            'payout_batch' => null,
        ];

        if ($interestConfig !== null) {
            $payoutExists = $interestConfig->payouts()->exists();
            $interestSummary['payout_batch'] = $payoutExists
                ? $interestConfig->payouts()->selectRaw('status, COUNT(*) as count')->groupBy('status')->get()
                    ->mapWithKeys(fn ($r) => [($r->status instanceof \BackedEnum ? $r->status->value : (string) $r->status) => (int) $r->count])
                : null;
        }

        // ── Failed payments (latest 5) ────────────────────────────────────────

        $failedPayments = SavingsContribution::query()
            ->excludingUnsubmittedTransfers()
            ->where('status', SavingsContributionStatus::FAILED->value)
            ->whereHas('savingsMonth', fn ($q) => $q->where('year', $year))
            ->with(['member:id,first_name,last_name', 'savingsMonth:id,month,year'])
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (SavingsContribution $c) => [
                'id'          => $c->id,
                'member'      => $c->member?->full_name,
                'covers_month' => $c->savingsMonth
                    ? SavingsCycle::monthName($c->savingsMonth->month)
                    : null,
                'amount'      => (float) $c->amount,
                'reason'      => $c->failure_reason ?? null,
                'date'        => $c->updated_at?->toDateString(),
            ]);

        // ── Recent activity (latest 10 audit logs) ────────────────────────────

        $recentActivity = AuditLog::query()
            ->with('actor:id,first_name,last_name')
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (AuditLog $log) => [
                'action'     => $log->resolveActionLabel(),
                'record'     => $log->resolveRecord(),
                'actor'      => $log->actor?->full_name,
                'type'       => $log->resolveType(),
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return $this->successResponse(
            data: [
                'year'                 => $year,
                'total_members'        => $totalMembers,
                'new_this_month'       => $newThisMonth,
                'active_savers'        => $activeSavers,
                'active_savers_percent' => $activeSaversPercent,
                'total_savings'        => $totalSavings !== null
                    ? number_format((float) $totalSavings, 2, '.', '')
                    : null,
                'pending_payments'     => $pendingPayments,
                'current_month_compliance' => $complianceData,
                'monthly_compliance'   => $monthlyCompliance,
                'interest_eligibility' => [
                    'eligible'     => $eligible,
                    'forfeited'    => $forfeited,
                    'late_payments' => $latePayments,
                    'missed_months' => $missedMonths,
                ],
                'interest'             => $interestSummary,
                'failed_payments'      => $failedPayments,
                'recent_activity'      => $recentActivity,
            ],
            message: 'Dashboard data retrieved successfully.'
        );
    }
}
