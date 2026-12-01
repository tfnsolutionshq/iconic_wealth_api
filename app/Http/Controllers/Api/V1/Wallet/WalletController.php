<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Wallet;

use App\Actions\Wallet\FundWalletAction;
use App\Actions\Wallet\RequestWithdrawalAction;
use App\Actions\Wallet\VerifyWalletFundingAction;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\FundWalletRequest;
use App\Http\Requests\Wallet\ListWalletTransactionsRequest;
use App\Http\Requests\Wallet\RequestWithdrawalRequest;
use App\Http\Requests\Wallet\VerifyWalletFundingRequest;
use App\Http\Resources\WalletTransactionResource;
use App\Models\User;
use App\Models\Wallet;
use App\Traits\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class WalletController extends Controller
{
    use ApiResponse;

    public function index(ListWalletTransactionsRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $wallet = $this->walletFor($member);

        return $this->successResponse(
            data: [
                'balance' => $wallet->balance ?? '0.00',
                'pending_topups' => $wallet->pendingTopups(),
                'pending_withdrawals' => $wallet->pendingWithdrawals(),
            ],
            message: 'Wallet retrieved successfully.',
        );
    }

    public function fund(FundWalletRequest $request, FundWalletAction $action): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $result = $action->execute($member, (string) $request->validated('amount'));

        return $this->successResponse(
            data: [
                'transaction' => (new WalletTransactionResource($result['transaction']))->resolve(),
                'payment' => [
                    'gateway' => 'paystack',
                    'reference' => $result['transaction']->reference,
                    'authorization_url' => $result['authorization_url'],
                    'access_code' => $result['access_code'],
                    'status' => WalletTransactionStatus::PENDING->value,
                ],
            ],
            message: 'Wallet funding initialized. Complete the payment on Paystack to credit your wallet.',
            code: Response::HTTP_CREATED,
        );
    }

    public function verify(VerifyWalletFundingRequest $request, string $reference, VerifyWalletFundingAction $action): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $transaction = $action->execute($member, $reference);

        return $this->successResponse(
            data: (new WalletTransactionResource($transaction))->resolve(),
            message: match ($transaction->status) {
                WalletTransactionStatus::COMPLETED => 'Payment confirmed. Your wallet has been credited.',
                WalletTransactionStatus::FAILED => 'The payment was not successful.',
                default => 'The payment is still awaiting confirmation from Paystack.',
            },
        );
    }

    public function withdraw(RequestWithdrawalRequest $request, RequestWithdrawalAction $action): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $transaction = $action->execute(
            $member,
            (string) $request->validated('amount'),
            $request->validated('note'),
        );

        return $this->successResponse(
            data: (new WalletTransactionResource($transaction))->resolve(),
            message: 'Withdrawal request submitted. It will be processed once approved by an admin.',
            code: Response::HTTP_CREATED,
        );
    }

    public function transactions(ListWalletTransactionsRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();
        $filter = $validated['filter'] ?? null;

        $query = $member->walletTransactions()
            ->when($filter === 'money_in', fn (Builder $q) => $q->whereIn('type', [
                WalletTransactionType::TOPUP->value,
                WalletTransactionType::PAYOUT->value,
            ]))
            ->when($filter === 'money_out', fn (Builder $q) => $q->where('type', WalletTransactionType::WITHDRAWAL->value))
            ->when($filter === 'pending', fn (Builder $q) => $q->where('status', WalletTransactionStatus::PENDING->value))
            ->when($filter === 'failed', fn (Builder $q) => $q->where('status', WalletTransactionStatus::FAILED->value))
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: WalletTransactionResource::collection($query->items())->resolve(),
            message: 'Wallet transactions retrieved successfully.',
            meta: $this->paginationMeta($query),
        );
    }

    private function walletFor(User $member): Wallet
    {
        return Wallet::query()->firstOrCreate(
            ['member_id' => $member->getKey()],
            ['balance' => '0.00'],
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
