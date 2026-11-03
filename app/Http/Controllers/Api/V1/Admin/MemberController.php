<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ApproveMemberAction;
use App\Actions\Admin\RejectMemberAction;
use App\Actions\Admin\SuspendMemberAction;
use App\DataTransferObjects\Auth\RejectMemberData;
use App\DataTransferObjects\Auth\SuspendMemberData;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveMemberRequest;
use App\Http\Requests\Admin\ListMembersRequest;
use App\Http\Requests\Admin\RejectMemberRequest;
use App\Http\Requests\Admin\ShowMemberRequest;
use App\Http\Requests\Admin\SuspendMemberRequest;
use App\Http\Resources\MemberResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class MemberController extends Controller
{
    use ApiResponse;

    public function index(ListMembersRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = User::query()
            ->members()
            ->with('referredBy')
            ->when(
                isset($validated['status']),
                fn (Builder $query): Builder => $query->where('status', $validated['status'])
            )
            ->when(
                isset($validated['search']),
                function (Builder $query) use ($validated): Builder {
                    $search = trim($validated['search']);

                    return $query->where(function (Builder $query) use ($search): void {
                        $like = '%'.$search.'%';

                        $query->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like)
                            ->orWhere('member_id', 'like', $like);
                    });
                }
            )
            ->latest();

        $members = $query->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: MemberResource::collection($members->items())->resolve(),
            message: 'Members retrieved successfully.',
            meta: [
                'current_page' => $members->currentPage(),
                'per_page' => $members->perPage(),
                'last_page' => $members->lastPage(),
                'total' => $members->total(),
            ]
        );
    }

    public function show(
        ShowMemberRequest $request,
        User $member,
        AuditLogger $auditLogger
    ): JsonResponse {
        $this->ensureMember($member);
        $member->load('referredBy');

        /** @var User|null $actor */
        $actor = $request->user();
        if ($actor !== null) {
            $auditLogger->log(
                actor: $actor,
                action: 'member.viewed',
                auditable: $member,
                payload: [
                    'record' => $member->member_id ?? $member->full_name,
                    'change' => '—',
                    'type' => 'access',
                ],
            );
        }

        return $this->successResponse(
            data: new MemberResource($member),
            message: 'Member retrieved successfully.'
        );
    }

    public function approve(
        ApproveMemberRequest $request,
        User $member,
        ApproveMemberAction $action
    ): JsonResponse {
        $this->ensureMember($member);

        /** @var User $actor */
        $actor = $request->user();

        $member = $action->execute($actor, $member);

        return $this->successResponse(
            data: new MemberResource($member),
            message: 'Member approved successfully.'
        );
    }

    public function reject(
        RejectMemberRequest $request,
        User $member,
        RejectMemberAction $action
    ): JsonResponse {
        $this->ensureMember($member);

        /** @var User $actor */
        $actor = $request->user();

        $member = $action->execute($actor, $member, RejectMemberData::fromArray($request->validated()));

        return $this->successResponse(
            data: new MemberResource($member),
            message: 'Member registration rejected.'
        );
    }

    public function suspend(
        SuspendMemberRequest $request,
        User $member,
        SuspendMemberAction $action
    ): JsonResponse {
        $this->ensureMember($member);

        /** @var User $actor */
        $actor = $request->user();

        $member = $action->execute($actor, $member, SuspendMemberData::fromArray($request->validated()));

        return $this->successResponse(
            data: new MemberResource($member),
            message: 'Member suspended successfully.'
        );
    }

    private function ensureMember(User $member): void
    {
        abort_unless($member->user_type === UserType::MEMBER, Response::HTTP_NOT_FOUND);
    }
}
