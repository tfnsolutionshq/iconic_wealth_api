<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Savings;

use App\Actions\Savings\LockSavingsMonthAction;
use App\Actions\Savings\RecordSavingsContributionAction;
use App\Actions\Savings\SetSavingsTargetAction;
use App\Actions\Savings\VerifySavingsContributionAction;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\SavingsCycleNotAssignedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Savings\ListSavingsContributionsRequest;
use App\Http\Requests\Savings\ListSavingsMonthsRequest;
use App\Http\Requests\Savings\LockSavingsMonthRequest;
use App\Http\Requests\Savings\RecordSavingsContributionRequest;
use App\Http\Requests\Savings\SetSavingsTargetRequest;
use App\Http\Requests\Savings\VerifySavingsContributionRequest;
use App\Http\Requests\Savings\ViewSavingsSummaryRequest;
use App\Http\Resources\SavingsContributionResource;
use App\Http\Resources\SavingsMonthResource;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use App\Traits\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class SavingsAccountController extends Controller
{
    use ApiResponse;

    public function index(
        ViewSavingsSummaryRequest $request,
        SavingsPeriodResolver $periods,
        SavingsSettings $settings
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $activeMonth = $periods->activeMonth($member);
        $activeMonth?->setRelation('member', $member);
        $year = (int) now()->format('Y');
        $cycleYear = $periods->resolveCycleYear($member, $year);
        $nextPeriod = $this->nextPeriod($member, $activeMonth, $periods);

        $isCatchUp = $activeMonth !== null
            ? $periods->isCatchUpMonth($member, (int) $activeMonth->year, (int) $activeMonth->month)
            : ($nextPeriod['is_catch_up'] ?? false);

        return $this->successResponse(
            data: [
                'is_catch_up' => $isCatchUp,
                'active_month' => $activeMonth === null
                    ? null
                    : (new SavingsMonthResource($activeMonth))->resolve(),
                'next_period' => $nextPeriod,
                'summary' => $this->summary($member, $year),
                'payout_journey' => $this->payoutJourney($member, $year, $cycleYear, $settings),
                'settings' => [
                    'minimum_per_payment' => $settings->minimumPerPayment($cycleYear),
                    'platform_charge_per_payment' => $settings->platformChargePerPayment($cycleYear),
                ],
            ],
            message: 'Savings account retrieved successfully.'
        );
    }

    public function months(ListSavingsMonthsRequest $request, SavingsPeriodResolver $periods): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $year = (int) ($request->validated('year') ?? now()->format('Y'));

        // The member's first savings month determines when they started
        $firstMonth = $member->savingsMonths()
            ->orderBy('year')
            ->orderBy('month')
            ->value('month');

        // Load all real rows for the requested year
        $rows = $member->savingsMonths()
            ->withCount('contributions')
            ->withSum(
                ['contributions as confirmed_total' => fn (Builder $query): Builder => $query->where(
                    'status',
                    SavingsContributionStatus::CONFIRMED->value
                )],
                'net_amount'
            )
            ->where('year', $year)
            ->get()
            ->each->setRelation('member', $member)
            ->keyBy('month');

        $calendar = [];

        for ($m = SavingsCycle::FIRST_MONTH; $m <= SavingsCycle::LAST_MONTH; $m++) {
            if ($rows->has($m)) {
                $calendar[] = (new SavingsMonthResource($rows->get($m)))->resolve();
                continue;
            }

            // Before the member's first month — not started
            if ($firstMonth !== null && $m < $firstMonth) {
                $calendar[] = [
                    'id' => null,
                    'year' => $year,
                    'month' => $m,
                    'period' => SavingsCycle::periodKey($year, $m),
                    'month_name' => SavingsCycle::monthName($m),
                    'is_catch_up' => false,
                    'status' => SavingsMonthStatus::NOT_STARTED->value,
                    'status_label' => SavingsMonthStatus::NOT_STARTED->label(),
                    'target_amount' => null,
                    'saved_amount' => '0.00',
                    'remaining_amount' => '0.00',
                    'progress_percentage' => null,
                    'target_met' => false,
                    'contributions_count' => 0,
                    'close_note' => null,
                    'deadline' => SavingsCycle::deadline($year, $m)->toIso8601String(),
                ];
                continue;
            }

            // After member started but no row yet — upcoming or missed
            $deadline = SavingsCycle::deadline($year, $m);
            $isPast = $deadline->isPast();
            $isProtected = $periods->isProtectedFromDefault($member, $year, $m);

            $status = ($isPast && ! $isProtected)
                ? SavingsMonthStatus::DEFAULTED
                : SavingsMonthStatus::UPCOMING;

            $calendar[] = [
                'id' => null,
                'year' => $year,
                'month' => $m,
                'period' => SavingsCycle::periodKey($year, $m),
                'month_name' => SavingsCycle::monthName($m),
                'is_catch_up' => $periods->isCatchUpMonth($member, $year, $m),
                'status' => $status->value,
                'status_label' => $status->label(),
                'target_amount' => null,
                'saved_amount' => '0.00',
                'remaining_amount' => '0.00',
                'progress_percentage' => null,
                'target_met' => false,
                'contributions_count' => 0,
                'close_note' => ($isPast && ! $isProtected) ? 'Closed automatically after '.$deadline->format('D j M') : null,
                'deadline' => $deadline->toIso8601String(),
            ];
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->validated('search'));
            $calendar = array_values(array_filter($calendar, fn ($item) => 
                str_contains((string) $item['period'], $search) || 
                str_contains(strtolower((string) $item['month_name']), strtolower($search))
            ));
        }

        $perPage = (int) ($request->validated('per_page') ?? 15);
        $page = (int) ($request->validated('page') ?? 1);
        $total = count($calendar);
        $slice = array_slice($calendar, ($page - 1) * $perPage, $perPage);
        $lastPage = max(1, (int) ceil($total / $perPage));

        return $this->successResponse(
            data: $slice,
            message: 'Savings months retrieved successfully.',
            meta: [
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => $lastPage,
                'total' => $total,
            ],
        );
    }

    public function contributions(ListSavingsContributionsRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();

        $contributions = $member->savingsContributions()
            ->with('savingsMonth')
            ->when(
                isset($validated['status']),
                fn (Builder $query): Builder => $query->where('status', $validated['status'])
            )
            ->when(
                isset($validated['from']),
                fn (Builder $query): Builder => $query->whereDate('created_at', '>=', $validated['from'])
            )
            ->when(
                isset($validated['to']),
                fn (Builder $query): Builder => $query->whereDate('created_at', '<=', $validated['to'])
            )
            ->when(
                isset($validated['search']),
                function (Builder $query) use ($validated): Builder {
                    $like = '%'.trim((string) $validated['search']).'%';

                    return $query->where(function (Builder $query) use ($like): void {
                        $query->where('reference', 'like', $like)
                            ->orWhere('gateway_reference', 'like', $like)
                            ->orWhere('channel', 'like', $like);
                    });
                }
            )
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: SavingsContributionResource::collection($contributions->items())->resolve(),
            message: 'Savings contributions retrieved successfully.',
            meta: $this->paginationMeta($contributions),
        );
    }

    public function setTarget(SetSavingsTargetRequest $request, SetSavingsTargetAction $action): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $month = $action->execute($member, (string) $request->validated('target_amount'));

        return $this->successResponse(
            data: new SavingsMonthResource($month),
            message: 'Savings target set successfully.'
        );
    }

    public function lock(
        LockSavingsMonthRequest $request,
        SavingsMonth $savingsMonth,
        LockSavingsMonthAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $month = $action->execute($member, $savingsMonth);

        return $this->successResponse(
            data: new SavingsMonthResource($month),
            message: 'Savings month locked successfully. You can now set a target for the next month.'
        );
    }

    public function contribute(
        RecordSavingsContributionRequest $request,
        RecordSavingsContributionAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $result = $action->execute(
            $member,
            (string) $request->validated('amount'),
            $request->validated('channel'),
        );

        $contribution = $result->contribution;
        $month = $contribution->savingsMonth;
        $payment = $result->payment;

        if ($payment === null) {
            return $this->successResponse(
                data: $this->contributionPayload($contribution),
                message: $month !== null && $month->targetMet()
                    ? 'Payment recorded. Your savings target for this month has been met.'
                    : 'Savings payment recorded successfully.',
                code: Response::HTTP_CREATED,
            );
        }

        return $this->successResponse(
            data: $this->contributionPayload($contribution) + [
                'payment' => [
                    'gateway' => $contribution->channel,
                    'reference' => $contribution->reference,
                    'authorization_url' => $payment->redirectUrl,
                    'access_code' => $payment->accessCode,
                    'status' => SavingsContributionStatus::PENDING->value,
                ],
            ],
            message: 'Savings payment initialized. Complete the payment on Paystack to confirm your contribution.',
            code: Response::HTTP_CREATED,
        );
    }

    public function verify(
        VerifySavingsContributionRequest $request,
        string $reference,
        VerifySavingsContributionAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $contribution = $action->execute($member, $reference);

        return $this->successResponse(
            data: $this->contributionPayload($contribution),
            message: match ($contribution->status) {
                SavingsContributionStatus::CONFIRMED => 'Payment confirmed. Your savings has been credited.',
                SavingsContributionStatus::FAILED => 'The payment was not successful.',
                default => 'The payment is still awaiting confirmation from Paystack.',
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function contributionPayload(SavingsContribution $contribution): array
    {
        $month = $contribution->savingsMonth;

        return [
            'contribution' => (new SavingsContributionResource($contribution))->resolve(),
            'savings_month' => $month === null ? null : (new SavingsMonthResource($month))->resolve(),
            'target_met' => $month?->targetMet() ?? false,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextPeriod(User $member, ?SavingsMonth $activeMonth, SavingsPeriodResolver $periods): ?array
    {
        if ($activeMonth !== null) {
            return null;
        }

        try {
            [$year, $month] = $periods->startPeriod($member);
        } catch (SavingsCycleNotAssignedException) {
            return null;
        }

        if ($year > (int) now()->format('Y')) {
            return null;
        }

        return [
            'year' => $year,
            'month' => $month,
            'period' => SavingsCycle::periodKey($year, $month),
            'month_name' => SavingsCycle::monthName($month),
            'is_catch_up' => $periods->isCatchUpMonth($member, $year, $month),
            'deadline' => SavingsCycle::deadline($year, $month)->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(User $member, int $year): array
    {
        $savedThisYear = bcadd(
            (string) $member->savingsContributions()
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->whereHas('savingsMonth', fn (Builder $q) => $q->where('year', $year))
                ->sum('net_amount'),
            '0',
            2
        );

        $totalSaved = bcadd(
            (string) $member->savingsContributions()
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->sum('net_amount'),
            '0',
            2
        );

        $months = $member->savingsMonths()
            ->where('year', $year)
            ->where(function (Builder $query): void {
                $query->whereIn('status', [
                    SavingsMonthStatus::LOCKED->value,
                    SavingsMonthStatus::DEFAULTED->value,
                ])->orWhereHas('contributions', fn (Builder $q) => $q->where('status', SavingsContributionStatus::CONFIRMED->value));
            })
            ->orderBy('month')
            ->get();

        $closedCount = $months->count();
        $targetMetCount = $months->filter(fn (SavingsMonth $m) => $m->status === SavingsMonthStatus::LOCKED || $m->targetMet())->count();

        $streak = 0;
        foreach ($months->reverse() as $m) {
            if ($m->status === SavingsMonthStatus::LOCKED) {
                $streak++;
            } else {
                break;
            }
        }

        return [
            'year' => $year,
            'saved_this_year' => $savedThisYear,
            'total_saved' => $totalSaved,
            'total_months' => $closedCount,
            'months_target_met' => $targetMetCount,
            'defaulted_months' => $closedCount - $targetMetCount,
            'streak' => $streak,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payoutJourney(User $member, int $year, ?int $cycleYear, SavingsSettings $settings): array
    {
        $firstMonth = SavingsCycle::monthName(SavingsCycle::FIRST_MONTH);
        $lastMonth = SavingsCycle::monthName(SavingsCycle::LAST_MONTH);
        $activeMonthName = SavingsCycle::monthName((int) now()->format('n'));
        $payoutDate = $settings->payoutDate($cycleYear);

        // Step 1 is active as soon as the member has savings this year
        $hasSavings = $member->savingsMonths()->where('year', $year)->exists();

        return [
            'year' => $year,
            'payout_date' => $payoutDate,
            'steps' => [
                [
                    'step' => 1,
                    'title' => 'Saving year',
                    'description' => "{$firstMonth}–{$lastMonth} · {$activeMonthName} open",
                    'completed' => $hasSavings,
                    'active' => true,
                ],
                [
                    'step' => 2,
                    'title' => 'Interest calculated',
                    'description' => 'After '.SavingsCycle::monthName(SavingsCycle::LAST_MONTH).' closes on '
                        .SavingsCycle::deadline($year, SavingsCycle::LAST_MONTH)->format('D j M'),
                    'completed' => false,
                    'active' => false,
                ],
                [
                    'step' => 3,
                    'title' => 'Approval',
                    'description' => 'Interest and payout approved by Iconic Wealth Hub',
                    'completed' => false,
                    'active' => false,
                ],
                [
                    'step' => 4,
                    'title' => 'Payout day',
                    'description' => 'You withdraw your savings and interest',
                    'completed' => false,
                    'active' => false,
                ],
            ],
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @return array<string, int>
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];
    }
}
