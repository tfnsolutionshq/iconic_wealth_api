<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Activity;

use App\Enums\SavingsContributionStatus;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activity\ListActivityRequest;
use App\Http\Resources\SavingsContributionResource;
use App\Http\Resources\WalletTransactionResource;
use App\Models\SavingsContribution;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class ActivityController extends Controller
{
    use ApiResponse;

    public function index(ListActivityRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $filter = $request->validated('filter');
        $search = $request->validated('search');
        $perPage = (int) ($request->validated('per_page') ?? 15);
        $page = (int) ($request->validated('page') ?? 1);

        $items = collect();

        if ($filter === null || $filter === 'contributions' || $filter === 'pending' || $filter === 'failed') {
            $items = $items->merge($this->contributions($member, $filter, $search));
        }

        if ($filter === null || $filter === 'payouts' || $filter === 'pending' || $filter === 'failed') {
            $items = $items->merge($this->walletTransactions($member, $filter, $search));
        }

        $sorted = $items->sortByDesc('created_at')->values();

        $total = $sorted->count();
        $offset = ($page - 1) * $perPage;
        $pageItems = $sorted->slice($offset, $perPage)->values();

        return $this->successResponse(
            data: $pageItems,
            message: 'Activity retrieved successfully.',
            meta: [
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => (int) ceil($total / $perPage) ?: 1,
                'total' => $total,
            ],
        );
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function contributions(User $member, ?string $filter, ?string $search): Collection
    {
        return $member->savingsContributions()
            ->excludingUnsubmittedTransfers()
            ->with('savingsMonth')
            ->when(
                $filter === 'pending',
                fn (Builder $q) => $q->where('status', SavingsContributionStatus::PENDING->value)
            )
            ->when(
                $filter === 'failed',
                fn (Builder $q) => $q->where('status', SavingsContributionStatus::FAILED->value)
            )
            ->when($search !== null, function (Builder $q) use ($search): void {
                $like = '%'.trim($search).'%';
                $q->where(function (Builder $q) use ($like, $search): void {
                    $q->where('reference', 'like', $like)
                        ->orWhere('amount', 'like', $like)
                        ->orWhereHas('savingsMonth', fn (Builder $q) => $q->where('period', 'like', $like));
                });
            })
            ->get()
            ->map(fn (SavingsContribution $c): array => [
                'kind' => 'contribution',
                'created_at' => $c->created_at,
                'data' => (new SavingsContributionResource($c))->resolve(),
            ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function walletTransactions(User $member, ?string $filter, ?string $search): Collection
    {
        return $member->walletTransactions()
            ->when(
                $filter === 'payouts',
                fn (Builder $q) => $q->whereIn('type', [
                    WalletTransactionType::PAYOUT->value,
                    WalletTransactionType::WITHDRAWAL->value,
                    WalletTransactionType::REVERSAL->value,
                ])
            )
            ->when(
                $filter === 'pending',
                fn (Builder $q) => $q->where('status', WalletTransactionStatus::PENDING->value)
            )
            ->when(
                $filter === 'failed',
                fn (Builder $q) => $q->where('status', WalletTransactionStatus::FAILED->value)
            )
            ->when($search !== null, function (Builder $q) use ($search): void {
                $like = '%'.trim($search).'%';
                $q->where(function (Builder $q) use ($like): void {
                    $q->where('reference', 'like', $like)
                        ->orWhere('amount', 'like', $like);
                });
            })
            ->get()
            ->map(fn (WalletTransaction $t): array => [
                'kind' => 'wallet_transaction',
                'created_at' => $t->created_at,
                'data' => (new WalletTransactionResource($t))->resolve(),
            ]);
    }
}
