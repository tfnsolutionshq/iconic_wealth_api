<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Enums\WalletTransactionStatus;
use App\Http\Controllers\Controller;
use App\Models\SavingsContribution;
use App\Models\WalletTransaction;
use App\Support\Permissions;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TransactionController extends Controller
{
    use ApiResponse;

    /**
     * Unified admin transaction list: savings contributions + wallet transactions.
     *
     * Query params:
     *   status  – all | successful | pending | failed | late  (default: all)
     *   type    – all | contributions | payouts               (default: all)
     *   date    – all | today | last_7_days | last_30_days    (default: all)
     *   search  – member name, reference, or amount
     *   per_page – default 20
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize(Permissions::TRANSACTIONS_VIEW_ANY);

        $status  = $request->query('status', 'all');
        $type    = $request->query('type', 'all');
        $date    = $request->query('date', 'all');
        $search  = $request->query('search');
        $perPage = max(1, (int) $request->query('per_page', 20));

        $dateFrom = match ($date) {
            'today'       => Carbon::today(),
            'last_7_days' => Carbon::now()->subDays(7)->startOfDay(),
            'last_30_days'=> Carbon::now()->subDays(30)->startOfDay(),
            default       => null,
        };

        $contributions = collect();
        $walletTxs     = collect();

        // ── Savings contributions ────────────────────────────────────────────
        if ($type === 'all' || $type === 'contributions') {
            $contributions = SavingsContribution::query()
                ->excludingUnsubmittedTransfers()
                ->with(['member:id,member_id,first_name,last_name', 'savingsMonth:id,month,year,status'])
                ->when($dateFrom, fn (Builder $q) => $q->where('created_at', '>=', $dateFrom))
                ->when($search, function (Builder $q) use ($search): void {
                    $like = '%'.$search.'%';
                    $q->where(fn (Builder $q) => $q
                        ->where('reference', 'like', $like)
                        ->orWhere('amount', 'like', $like)
                        ->orWhereHas('member', fn (Builder $q) => $q
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('member_id', 'like', $like)
                        )
                    );
                })
                ->get()
                ->map(fn (SavingsContribution $c) => $this->formatContribution($c));

            // Apply status filter after mapping (needs derived 'late' status)
            if ($status !== 'all') {
                $contributions = $contributions->filter(
                    fn ($row) => $row['status'] === $status
                )->values();
            }
        }

        // ── Wallet transactions ──────────────────────────────────────────────
        if ($type === 'all' || $type === 'payouts') {
            $walletTxs = WalletTransaction::query()
                ->with('member:id,member_id,first_name,last_name')
                ->when($dateFrom, fn (Builder $q) => $q->where('created_at', '>=', $dateFrom))
                ->when($status !== 'all' && $status !== 'late', function (Builder $q) use ($status): void {
                    $mapped = match ($status) {
                        'successful' => WalletTransactionStatus::COMPLETED->value,
                        'pending'    => WalletTransactionStatus::PENDING->value,
                        'failed'     => WalletTransactionStatus::FAILED->value,
                        default      => null,
                    };
                    if ($mapped) {
                        $q->where('status', $mapped);
                    }
                })
                ->when($status === 'late', fn (Builder $q) => $q->whereRaw('0 = 1')) // wallet txs have no "late"
                ->when($search, function (Builder $q) use ($search): void {
                    $like = '%'.$search.'%';
                    $q->where(fn (Builder $q) => $q
                        ->where('reference', 'like', $like)
                        ->orWhere('amount', 'like', $like)
                        ->orWhereHas('member', fn (Builder $q) => $q
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('member_id', 'like', $like)
                        )
                    );
                })
                ->get()
                ->map(fn (WalletTransaction $tx) => $this->formatWalletTransaction($tx));
        }

        // ── Merge, sort, paginate ────────────────────────────────────────────
        $all = $contributions->concat($walletTxs)
            ->sortByDesc('date')
            ->values();

        $counts = $this->statusCounts($all);

        $page  = max(1, (int) $request->query('page', 1));
        $total = $all->count();
        $items = $all->forPage($page, $perPage)->values();

        return $this->successResponse(
            data: $items,
            message: 'Transactions retrieved successfully.',
            meta: [
                'current_page' => $page,
                'per_page'     => $perPage,
                'last_page'    => (int) ceil($total / $perPage),
                'total'        => $total,
                'counts'       => $counts,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formatContribution(SavingsContribution $c): array
    {
        $isLate = $c->savingsMonth?->status === SavingsMonthStatus::DEFAULTED
            && $c->status === SavingsContributionStatus::CONFIRMED;

        $status = match (true) {
            $isLate => 'late',
            $c->status === SavingsContributionStatus::CONFIRMED => 'successful',
            $c->status === SavingsContributionStatus::PENDING   => 'pending',
            default => 'failed',
        };

        return [
            'id'               => $c->id,
            'type'             => 'contribution',
            'type_label'       => 'Savings contribution',
            'date'             => $c->created_at?->toIso8601String(),
            'member'           => $this->memberSnippet($c->member),
            'description'      => $c->savingsMonth
                ? 'Savings – '.$c->savingsMonth->monthName().' '.$c->savingsMonth->year
                : 'Savings contribution',
            'amount'           => (float) $c->amount,
            'platform_charge'  => (float) $c->platform_charge,
            'net_amount'       => (float) $c->net_amount,
            'reference'        => $c->reference,
            'gateway_reference'=> $c->gateway_reference,
            'status'           => $status,
            'reason'           => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatWalletTransaction(WalletTransaction $tx): array
    {
        $status = match ($tx->status) {
            WalletTransactionStatus::COMPLETED => 'successful',
            WalletTransactionStatus::PENDING   => 'pending',
            default                            => 'failed',
        };

        return [
            'id'               => $tx->id,
            'type'             => $tx->type->value,
            'type_label'       => $tx->type->label(),
            'date'             => $tx->created_at?->toIso8601String(),
            'member'           => $this->memberSnippet($tx->member),
            'description'      => $tx->note ?? $tx->type->label(),
            'amount'           => (float) $tx->amount,
            'platform_charge'  => null,
            'net_amount'       => null,
            'reference'        => $tx->reference,
            'gateway_reference'=> $tx->gateway_reference ?? null,
            'status'           => $status,
            'reason'           => $tx->note,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(Collection $all): array
    {
        return [
            'all'        => $all->count(),
            'successful' => $all->where('status', 'successful')->count(),
            'pending'    => $all->where('status', 'pending')->count(),
            'failed'     => $all->where('status', 'failed')->count(),
            'late'       => $all->where('status', 'late')->count(),
        ];
    }

    /**
     * @return array<string, string|null>|null
     */
    private function memberSnippet(mixed $member): ?array
    {
        if ($member === null) {
            return null;
        }

        return [
            'id'        => $member->id,
            'member_id' => $member->member_id,
            'name'      => $member->full_name,
        ];
    }
}
