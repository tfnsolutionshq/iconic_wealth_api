<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Payout;

use App\Actions\Payout\RequestPayoutAccountChangeAction;
use App\Actions\Payout\SetupPayoutBankAccountAction;
use App\DataTransferObjects\Payout\RequestPayoutAccountChangeData;
use App\DataTransferObjects\Payout\SetupPayoutBankAccountData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payout\ListMemberPayoutAccountChangeRequestsRequest;
use App\Http\Requests\Payout\RequestPayoutAccountChangeRequest;
use App\Http\Requests\Payout\SetupPayoutBankAccountRequest;
use App\Http\Requests\Payout\VerifyBankAccountRequest;
use App\Http\Requests\Payout\ViewPayoutAccountRequest;
use App\Http\Resources\PayoutBankAccountChangeRequestResource;
use App\Http\Resources\PayoutBankAccountResource;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use App\Services\PaystackService;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class PayoutAccountController extends Controller
{
    use ApiResponse;

    public function show(ViewPayoutAccountRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();

        $account = $member->payoutBankAccount()->first();
        $pendingChangeRequest = $member->payoutBankAccountChangeRequests()
            ->pending()
            ->latest()
            ->first();

        return $this->successResponse(
            data: [
                'account' => $account === null ? null : (new PayoutBankAccountResource($account))->resolve(),
                'pending_change_request' => $pendingChangeRequest === null
                    ? null
                    : (new PayoutBankAccountChangeRequestResource($pendingChangeRequest))->resolve(),
            ],
            message: 'Payout account details retrieved successfully.'
        );
    }

    public function banks(ViewPayoutAccountRequest $request, PaystackService $paystack): JsonResponse
    {
        $banks = $paystack->listBanks();

        if ($search = $request->query('search')) {
            $search = strtolower(trim((string) $search));
            $banks = array_values(array_filter(
                $banks,
                fn (array $bank): bool => str_contains(strtolower((string) ($bank['name'] ?? '')), $search)
            ));
        }

        return $this->successResponse(
            data: $banks,
            message: 'Banks retrieved successfully.'
        );
    }

    public function verify(VerifyBankAccountRequest $request, PaystackService $paystack): JsonResponse
    {
        $bankCode = (string) $request->validated('bank_code');
        $accountNumber = (string) $request->validated('account_number');

        $resolved = $paystack->resolveAccountNumber($accountNumber, $bankCode);
        $bankName = $paystack->findBankName($bankCode);

        return $this->successResponse(
            data: [
                'bank_code' => $bankCode,
                'bank_name' => $bankName,
                'account_number' => (string) ($resolved['account_number'] ?? $accountNumber),
                'account_name' => (string) $resolved['account_name'],
            ],
            message: 'Bank account name resolved successfully.'
        );
    }

    public function setup(
        SetupPayoutBankAccountRequest $request,
        SetupPayoutBankAccountAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $account = $action->execute(
            $member,
            SetupPayoutBankAccountData::fromArray($request->validated())
        );

        return $this->successResponse(
            data: new PayoutBankAccountResource($account),
            message: 'Payout bank account configured successfully.',
            code: Response::HTTP_CREATED
        );
    }

    public function requestChange(
        RequestPayoutAccountChangeRequest $request,
        RequestPayoutAccountChangeAction $action
    ): JsonResponse {
        /** @var User $member */
        $member = $request->user();

        $changeRequest = $action->execute(
            $member,
            RequestPayoutAccountChangeData::fromArray($request->validated())
        );

        return $this->successResponse(
            data: new PayoutBankAccountChangeRequestResource($changeRequest),
            message: 'Payout account change request submitted and awaiting administrator approval.',
            code: Response::HTTP_ACCEPTED
        );
    }

    public function changeRequests(ListMemberPayoutAccountChangeRequestsRequest $request): JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $validated = $request->validated();

        $query = $member->payoutBankAccountChangeRequests()
            ->with('reviewedBy')
            ->when(
                isset($validated['status']),
                fn (Builder $query): Builder => $query->where('status', $validated['status'])
            )
            ->when(
                isset($validated['search']),
                function (Builder $query) use ($validated): Builder {
                    $like = '%'.trim((string) $validated['search']).'%';

                    return $query->where(function (Builder $query) use ($like): void {
                        $query->where('reason', 'like', $like)
                            ->orWhere('new_account_number', 'like', $like)
                            ->orWhere('new_bank_name', 'like', $like)
                            ->orWhere('decision_reason', 'like', $like);
                    });
                }
            )
            ->latest();

        $changeRequests = $query->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: PayoutBankAccountChangeRequestResource::collection($changeRequests->items())->resolve(),
            message: 'Payout account change requests retrieved successfully.',
            meta: [
                'current_page' => $changeRequests->currentPage(),
                'per_page' => $changeRequests->perPage(),
                'last_page' => $changeRequests->lastPage(),
                'total' => $changeRequests->total(),
            ]
        );
    }
}
