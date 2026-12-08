<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Savings;

use App\Actions\Savings\BankTransfer\CancelBankTransferAction;
use App\Actions\Savings\BankTransfer\InitiateBankTransferAction;
use App\Actions\Savings\BankTransfer\MarkBankTransferPaidAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Savings\InitiateBankTransferRequest;
use App\Http\Requests\Savings\ListBankTransfersRequest;
use App\Http\Requests\Savings\ManageBankTransferRequest;
use App\Http\Resources\BankTransferPaymentResource;
use App\Models\BankTransferPayment;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A member paying a savings contribution by manual bank transfer.
 */
class BankTransferController extends Controller
{
    use ApiResponse;

    /**
     * Deprecated: the member's payment history, bank transfers included, is
     * GET /savings/contributions. Kept so existing callers keep working.
     */
    public function index(ListBankTransfersRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();
        $search = trim((string) ($validated['search'] ?? ''));

        $payments = BankTransferPayment::query()
            ->where('member_id', $member->getKey())
            ->with('contribution.savingsMonth')
            ->when(isset($validated['status']), fn (Builder $q) => $q->where('status', $validated['status']))
            ->when(isset($validated['from']), fn (Builder $q) => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q) => $q->whereDate('created_at', '<=', $validated['to']))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';

                $q->where(fn (Builder $q) => $q
                    ->where('narration_code', 'like', $like)
                    ->orWhereHas('contribution', fn (Builder $c) => $c->where('reference', 'like', $like)));
            })
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: BankTransferPaymentResource::collection($payments->items())->resolve(),
            message: 'Bank transfers retrieved successfully.',
            meta: [
                'current_page' => $payments->currentPage(),
                'per_page' => $payments->perPage(),
                'last_page' => $payments->lastPage(),
                'total' => $payments->total(),
            ],
        )->header('Deprecation', 'true');
    }

    public function store(InitiateBankTransferRequest $request, InitiateBankTransferAction $action): JsonResponse
    {
        $payment = $action->execute($request->user(), (string) $request->validated('amount'));

        return $this->successResponse(
            data: (new BankTransferPaymentResource($payment))->resolve(),
            message: 'Transfer the exact amount to the account shown and use the narration code as your payment narration. Tap "I have paid" once done.',
            code: Response::HTTP_CREATED,
        );
    }

    public function paid(ManageBankTransferRequest $request, string $payment, MarkBankTransferPaidAction $action): JsonResponse
    {
        return $this->successResponse(
            data: (new BankTransferPaymentResource($action->execute($request->user(), $payment)))->resolve(),
            message: 'Thanks. We will confirm your transfer and add it to your savings once it is approved.',
        );
    }

    public function cancel(ManageBankTransferRequest $request, string $payment, CancelBankTransferAction $action): JsonResponse
    {
        return $this->successResponse(
            data: (new BankTransferPaymentResource($action->execute($request->user(), $payment)))->resolve(),
            message: 'Bank transfer cancelled.',
        );
    }
}
