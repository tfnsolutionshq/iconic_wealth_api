<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Wallet\ApproveWithdrawalAction;
use App\Actions\Wallet\RejectWithdrawalAction;
use App\Enums\WalletTransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListWalletWithdrawalsRequest;
use App\Http\Resources\Admin\WalletWithdrawalResource;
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

    public function index(ListWalletWithdrawalsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? 'pending';
        $search = trim((string) ($validated['search'] ?? ''));

        $withdrawals = WalletTransaction::query()
            ->with('member.payoutBankAccount')
            ->where('type', WalletTransactionType::WITHDRAWAL->value)
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->when(isset($validated['from']), fn (Builder $q) => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q) => $q->whereDate('created_at', '<=', $validated['to']))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';

                $q->where(fn (Builder $q) => $q
                    ->where('reference', 'like', $like)
                    ->orWhereHas('member', fn (Builder $m) => $m
                        ->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('member_id', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone', 'like', $like))
                    ->orWhereHas('member.payoutBankAccount', fn (Builder $a) => $a
                        ->where('account_number', 'like', $like)
                        ->orWhere('account_name', 'like', $like)
                        ->orWhere('bank_name', 'like', $like)));
            })
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: WalletWithdrawalResource::collection($withdrawals->items())->resolve(),
            message: 'Withdrawal requests retrieved successfully.',
            meta: $this->paginationMeta($withdrawals),
        );
    }

    public function approve(Request $request, WalletTransaction $withdrawal, ApproveWithdrawalAction $action): JsonResponse
    {
        $this->authorize(Permissions::WALLET_MANAGE_WITHDRAWALS);

        $transaction = $action->execute($request->user(), $withdrawal);

        return $this->successResponse(
            data: (new WalletWithdrawalResource($transaction->load('member.payoutBankAccount')))->resolve(),
            message: 'Withdrawal approved successfully.',
        );
    }

    public function reject(Request $request, WalletTransaction $withdrawal, RejectWithdrawalAction $action): JsonResponse
    {
        $this->authorize(Permissions::WALLET_MANAGE_WITHDRAWALS);

        $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $transaction = $action->execute($request->user(), $withdrawal, $request->input('reason'));

        return $this->successResponse(
            data: (new WalletWithdrawalResource($transaction->load('member.payoutBankAccount')))->resolve(),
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
