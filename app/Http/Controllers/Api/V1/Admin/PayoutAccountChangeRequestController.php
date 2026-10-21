<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Payout\ApprovePayoutAccountChangeAction;
use App\Actions\Payout\RejectPayoutAccountChangeAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApprovePayoutAccountChangeRequest;
use App\Http\Requests\Admin\ListPayoutAccountChangeRequestsRequest;
use App\Http\Requests\Admin\RejectPayoutAccountChangeRequest;
use App\Http\Requests\Admin\ShowPayoutAccountChangeRequest;
use App\Http\Resources\PayoutBankAccountChangeRequestResource;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class PayoutAccountChangeRequestController extends Controller
{
    use ApiResponse;

    public function index(ListPayoutAccountChangeRequestsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = PayoutBankAccountChangeRequest::query()
            ->with(['user', 'reviewedBy'])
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
                        $query->where('reason', 'like', $like)
                            ->orWhere('decision_reason', 'like', $like)
                            ->orWhere('new_account_number', 'like', $like)
                            ->orWhere('current_account_number', 'like', $like)
                            ->orWhere('new_bank_name', 'like', $like)
                            ->orWhereHas('user', function (Builder $query) use ($like): void {
                                $query->where('first_name', 'like', $like)
                                    ->orWhere('last_name', 'like', $like)
                                    ->orWhere('email', 'like', $like)
                                    ->orWhere('member_id', 'like', $like);
                            });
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

    public function show(
        ShowPayoutAccountChangeRequest $request,
        PayoutBankAccountChangeRequest $changeRequest
    ): JsonResponse {
        $changeRequest->load(['user', 'reviewedBy', 'payoutBankAccount']);

        return $this->successResponse(
            data: new PayoutBankAccountChangeRequestResource($changeRequest),
            message: 'Payout account change request retrieved successfully.'
        );
    }

    public function approve(
        ApprovePayoutAccountChangeRequest $request,
        PayoutBankAccountChangeRequest $changeRequest,
        ApprovePayoutAccountChangeAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $changeRequest = $action->execute($actor, $changeRequest);
        $changeRequest->load(['user', 'reviewedBy']);

        return $this->successResponse(
            data: new PayoutBankAccountChangeRequestResource($changeRequest),
            message: 'Payout account change request approved successfully.'
        );
    }

    public function reject(
        RejectPayoutAccountChangeRequest $request,
        PayoutBankAccountChangeRequest $changeRequest,
        RejectPayoutAccountChangeAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $changeRequest = $action->execute(
            $actor,
            $changeRequest,
            (string) $request->validated('reason')
        );
        $changeRequest->load(['user', 'reviewedBy']);

        return $this->successResponse(
            data: new PayoutBankAccountChangeRequestResource($changeRequest),
            message: 'Payout account change request rejected successfully.'
        );
    }
}
