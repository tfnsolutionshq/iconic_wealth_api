<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Savings\ApproveSavingsSettingChangeAction;
use App\Actions\Savings\ChangeSavingsSettingAction;
use App\Actions\Savings\RejectSavingsSettingChangeAction;
use App\DataTransferObjects\Savings\ChangeSavingsSettingData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveSavingsSettingChangeRequest;
use App\Http\Requests\Admin\ListSavingsSettingChangeRequestsRequest;
use App\Http\Requests\Admin\RejectSavingsSettingChangeRequest;
use App\Http\Requests\Savings\ChangeSavingsSettingRequest;
use App\Http\Resources\SavingsSettingChangeRequestResource;
use App\Models\SavingsSettingChangeRequest;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class SavingsSettingChangeRequestController extends Controller
{
    use ApiResponse;

    public function index(ListSavingsSettingChangeRequestsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = SavingsSettingChangeRequest::query()
            ->with(['requestedBy', 'reviewedBy'])
            ->when(
                isset($validated['rule']),
                fn (Builder $query): Builder => $query->where('rule', $validated['rule'])
            )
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
                            ->orWhere('decision_reason', 'like', $like)
                            ->orWhere('proposed_value', 'like', $like)
                            ->orWhere('current_value', 'like', $like);
                    });
                }
            )
            ->latest();

        $changeRequests = $query->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: SavingsSettingChangeRequestResource::collection($changeRequests->items())->resolve(),
            message: 'Savings setting change requests retrieved successfully.',
            meta: [
                'current_page' => $changeRequests->currentPage(),
                'per_page' => $changeRequests->perPage(),
                'last_page' => $changeRequests->lastPage(),
                'total' => $changeRequests->total(),
            ]
        );
    }

    public function store(
        ChangeSavingsSettingRequest $request,
        ChangeSavingsSettingAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $changeRequest = $action->execute(
            $actor,
            ChangeSavingsSettingData::fromArray($request->validated())
        );

        $isPending = $changeRequest->isPending();

        return $this->successResponse(
            data: new SavingsSettingChangeRequestResource($changeRequest),
            message: $isPending
                ? 'Change request submitted and is pending super administrator approval.'
                : 'Savings setting updated successfully.',
            code: $isPending ? Response::HTTP_ACCEPTED : Response::HTTP_OK,
        );
    }

    public function approve(
        ApproveSavingsSettingChangeRequest $request,
        SavingsSettingChangeRequest $changeRequest,
        ApproveSavingsSettingChangeAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $changeRequest = $action->execute($actor, $changeRequest);

        return $this->successResponse(
            data: new SavingsSettingChangeRequestResource($changeRequest),
            message: 'Change request approved and savings setting updated.'
        );
    }

    public function reject(
        RejectSavingsSettingChangeRequest $request,
        SavingsSettingChangeRequest $changeRequest,
        RejectSavingsSettingChangeAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $changeRequest = $action->execute($actor, $changeRequest, $request->validated('reason'));

        return $this->successResponse(
            data: new SavingsSettingChangeRequestResource($changeRequest),
            message: 'Change request rejected.'
        );
    }
}
