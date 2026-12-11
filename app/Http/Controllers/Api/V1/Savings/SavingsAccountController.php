<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Savings;

use App\Actions\Savings\BankTransfer\CancelBankTransferAction;
use App\Actions\Savings\BankTransfer\InitiateBankTransferAction;
use App\Actions\Savings\BankTransfer\MarkBankTransferPaidAction;
use App\Actions\Savings\BuildInterestEligibilityAction;
use App\Actions\Savings\BuildPayoutJourneyAction;
use App\Actions\Savings\LockSavingsMonthAction;
use App\Actions\Savings\RecordSavingsContributionAction;
use App\Actions\Savings\SetSavingsTargetAction;
use App\Actions\Savings\VerifySavingsContributionAction;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\BankTransferException;
use App\Exceptions\SavingsCycleNotAssignedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Savings\ListSavingsContributionsRequest;
use App\Http\Requests\Savings\ManageBankTransferRequest;
use App\Http\Requests\Savings\ListSavingsMonthsRequest;
use App\Http\Requests\Savings\LockSavingsMonthRequest;
use App\Http\Requests\Savings\RecordSavingsContributionRequest;
use App\Http\Requests\Savings\SetSavingsTargetRequest;
use App\Http\Requests\Savings\VerifySavingsContributionRequest;
use App\Http\Requests\Savings\ViewSavingsSummaryRequest;
use App\Http\Resources\SavingsContributionResource;
use App\Http\Resources\SavingsMonthResource;
use App\Models\BankTransferPayment;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\SavingsCalendarBuilder;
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
        SavingsSettings $settings,
        BuildPayoutJourneyAction $journey,
        BuildInterestEligibilityAction $eligibility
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
                'interest_eligibility' => $eligibility->execute($member, $year),
                'payout_journey' => $journey->execute($member, $year, $cycleYear),
                'settings' => [
                    'minimum_per_payment' => $settings->minimumPerPayment($cycleYear),
                    'platform_charge_per_payment' => $settings->platformChargePerPayment($cycleYear),
                ],
            ],
            message: 'Savings account retrieved successfully.'
        );
    }

    public function months(ListSavingsMonthsRequest $request, SavingsCalendarBuilder $builder): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $year = (int) ($request->validated('year') ?? now()->format('Y'));

        $calendar = $builder->build($member, $year);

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
            ->excludingUnsubmittedTransfers()
            ->with(['savingsMonth', 'bankTransfer'])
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
                            ->orWhere('channel', 'like', $like)
                            ->orWhereHas('bankTransfer', fn (Builder $transfer) => $transfer->where('narration_code', 'like', $like));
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
        RecordSavingsContributionAction $action,
        InitiateBankTransferAction $bankTransfer
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        if ($request->validated('method') === 'bank_transfer') {
            return $this->startBankTransfer($member, (string) $request->validated('amount'), $bankTransfer);
        }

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
                    'method' => 'paystack',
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

    /**
     * The member says they have made the bank transfer for this contribution.
     */
    public function markPaid(
        ManageBankTransferRequest $request,
        string $reference,
        MarkBankTransferPaidAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $payment = $action->execute($member, $this->transferIdFor($member, $reference));

        return $this->successResponse(
            data: $this->contributionPayload($this->contributionOf($payment)),
            message: 'Thanks. We will confirm your transfer and add it to your savings once it is approved.',
        );
    }

    /**
     * The member cancels a bank transfer they have not yet said they paid.
     */
    public function cancelTransfer(
        ManageBankTransferRequest $request,
        string $reference,
        CancelBankTransferAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $payment = $action->execute($member, $this->transferIdFor($member, $reference));

        return $this->successResponse(
            data: $this->contributionPayload($this->contributionOf($payment)),
            message: 'Bank transfer cancelled.',
        );
    }

    private function startBankTransfer(User $member, string $amount, InitiateBankTransferAction $action): JsonResponse
    {
        $payment = $action->execute($member, $amount);
        $contribution = $this->contributionOf($payment);

        return $this->successResponse(
            data: $this->contributionPayload($contribution) + [
                'payment' => [
                    'method' => 'bank_transfer',
                    'gateway' => $contribution->channel,
                    'reference' => $contribution->reference,
                    'authorization_url' => null,
                    'access_code' => null,
                    'status' => SavingsContributionStatus::PENDING->value,
                    // What the member needs to make the transfer
                    'narration_code' => $payment->narration_code,
                    'amount' => $payment->amount,
                    'bank_account' => [
                        'bank_name' => $payment->bank_name,
                        'account_number' => $payment->account_number,
                        'account_name' => $payment->account_name,
                    ],
                ],
            ],
            message: 'Transfer the exact amount to the account shown and use the narration code as your payment narration. Then confirm that you have paid.',
            code: Response::HTTP_CREATED,
        );
    }

    private function contributionOf(BankTransferPayment $payment): SavingsContribution
    {
        return $payment->contribution->load(['savingsMonth', 'bankTransfer']);
    }

    /**
     * The member's own bank transfer for a contribution reference. A reference
     * that is not theirs, or was paid through Paystack, is simply not found.
     */
    private function transferIdFor(User $member, string $reference): string
    {
        $id = BankTransferPayment::query()
            ->where('member_id', $member->getKey())
            ->whereHas('contribution', fn (Builder $query) => $query->where('reference', $reference))
            ->value('id');

        return $id ?? throw BankTransferException::notFound();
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

        // The payment itself followed by its shares for later months
        $parts = collect([$contribution])->concat(
            $contribution->children()->with('savingsMonth')->orderBy('reference')->get()
        );

        $sum = fn (string $column): string => $parts->reduce(
            fn (string $total, SavingsContribution $part): string => bcadd($total, (string) $part->{$column}, 2),
            '0.00'
        );

        return [
            // The whole payment, however many months it was split across
            'total_paid' => $sum('amount'),
            'total_net' => $sum('net_amount'),
            'total_charge' => $sum('platform_charge'),
            'contribution' => (new SavingsContributionResource($contribution))->resolve(),
            // One entry per month the payment was credited to
            'allocations' => SavingsContributionResource::collection($parts)->resolve(),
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
