<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Wallet\ApproveWithdrawalAction;
use App\Actions\Wallet\RejectWithdrawalAction;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Http\Controllers\Controller;
use App\Http\Resources\WalletTransactionResource;
use App\Models\WalletTransaction;
use App\Support\Permissions;
use App\Traits\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletWithdrawalController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $this->authorize(Permissions::WALLET_MANAGE_WITHDRAWALS);

        $status = $request->query('status', 'pending');

        $withdrawals = WalletTransaction::query()
            ->with('member')
            ->where('type', WalletTransactionType::WITHDRAWAL->value)
            ->when(
                $status !== 'all',
                fn (Builder $q) => $q->where('status', $status)
            )
            ->latest()
            ->paginate((int) $request->query('per_page', 15));

        return $this->successResponse(
            data: WalletTransactionResource::collection($withdrawals->items())->resolve(),
            message: 'Withdrawal requests retrieved successfully.',
            meta: $this->paginationMeta($withdrawals),
        );
    }

    public function approve(Request $request, WalletTransaction $withdrawal, ApproveWithdrawalAction $action): JsonResponse
    {
        $this->authorize(Permissions::WALLET_MANAGE_WITHDRAWALS);

        $transaction = $action->execute($request->user(), $withdrawal);

        return $this->successResponse(
            data: (new WalletTransactionResource($transaction))->resolve(),
            message: 'Withdrawal approved successfully.',
        );
    }

    public function reject(Request $request, WalletTransaction $withdrawal, RejectWithdrawalAction $action): JsonResponse
    {
        $this->authorize(Permissions::WALLET_MANAGE_WITHDRAWALS);

        $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $transaction = $action->execute($request->user(), $withdrawal, $request->input('reason'));

        return $this->successResponse(
            data: (new WalletTransactionResource($transaction))->resolve(),
            message: 'Withdrawal rejected.',
        );
    }

    /**
     * @param LengthAwarePaginator<int, mixed> $paginator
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
