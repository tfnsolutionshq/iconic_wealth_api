<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Wallet;

use App\Actions\Wallet\CancelWithdrawalAction;
use App\Actions\Wallet\RequestWithdrawalAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\CancelWithdrawalRequest;
use App\Http\Requests\Wallet\ListWithdrawalsRequest;
use App\Http\Requests\Wallet\QuoteWithdrawalFeeRequest;
use App\Http\Requests\Wallet\RequestWithdrawalRequest;
use App\Http\Resources\WithdrawalRequestResource;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalRequest;
use App\Services\WithdrawalFeeCalculator;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class WithdrawalController extends Controller
{
    use ApiResponse;

    public function index(ListWithdrawalsRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();
        $search = trim((string) ($validated['search'] ?? ''));

        $withdrawals = WithdrawalRequest::query()
            ->with('walletTransaction')
            ->where('member_id', $member->getKey())
            ->when(isset($validated['status']), fn (Builder $q) => $q->where('status', $validated['status']))
            ->when(isset($validated['from']), fn (Builder $q) => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q) => $q->whereDate('created_at', '<=', $validated['to']))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';

                $q->where(fn (Builder $q) => $q
                    ->where('amount', 'like', $like)
                    ->orWhere('bank_name', 'like', $like)
                    ->orWhere('note', 'like', $like)
                    ->orWhereHas('walletTransaction', fn (Builder $t) => $t->where('reference', 'like', $like)));
            })
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: WithdrawalRequestResource::collection($withdrawals->items())->resolve(),
            message: 'Withdrawals retrieved successfully.',
            meta: [
                'current_page' => $withdrawals->currentPage(),
                'per_page' => $withdrawals->perPage(),
                'last_page' => $withdrawals->lastPage(),
                'total' => $withdrawals->total(),
            ],
        );
    }

    public function fee(QuoteWithdrawalFeeRequest $request, WithdrawalFeeCalculator $fees): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $quote = $fees->quote((string) $request->validated('amount'));
        $balance = bcadd((string) (Wallet::query()->where('member_id', $member->getKey())->value('balance') ?? '0'), '0', 2);

        return $this->successResponse(
            data: $quote + [
                'available_balance' => $balance,
                'sufficient' => bccomp($quote['total'], $balance, 2) <= 0,
            ],
            message: 'Withdrawal fee calculated successfully.',
        );
    }

    public function store(RequestWithdrawalRequest $request, RequestWithdrawalAction $action): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $withdrawal = $action->execute(
            $member,
            (string) $request->validated('amount'),
            $request->validated('note'),
            $request->validated('idempotency_key'),
        );

        return $this->successResponse(
            data: (new WithdrawalRequestResource($withdrawal->load('walletTransaction')))->resolve(),
            message: 'Withdrawal request submitted. It will be paid once approved.',
            code: $withdrawal->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    public function cancel(
        CancelWithdrawalRequest $request,
        WithdrawalRequest $withdrawal,
        CancelWithdrawalAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $withdrawal = $action->execute($member, $withdrawal);

        return $this->successResponse(
            data: (new WithdrawalRequestResource($withdrawal->load('walletTransaction')))->resolve(),
            message: 'Withdrawal cancelled.',
        );
    }
}
