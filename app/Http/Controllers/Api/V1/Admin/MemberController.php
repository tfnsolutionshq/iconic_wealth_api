<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ApproveMemberAction;
use App\Actions\Admin\CreateMemberAction;
use App\Actions\Admin\ReinstateUserAction;
use App\Actions\Admin\RejectMemberAction;
use App\Actions\Admin\SuspendUserAction;
use App\DataTransferObjects\Admin\CreateMemberData;
use App\DataTransferObjects\Auth\RejectMemberData;
use App\DataTransferObjects\Auth\SuspendUserData;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveMemberRequest;
use App\Http\Requests\Admin\CreateMemberRequest;
use App\Http\Requests\Admin\ListMembersRequest;
use App\Http\Requests\Admin\ReinstateUserRequest;
use App\Http\Requests\Admin\RejectMemberRequest;
use App\Http\Requests\Admin\ShowMemberRequest;
use App\Http\Requests\Admin\SuspendUserRequest;
use App\Http\Resources\MemberResource;
use App\Http\Resources\StaffResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class MemberController extends Controller
{
    use ApiResponse;

    public function store(CreateMemberRequest $request, CreateMemberAction $action): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $member = $action->execute($actor, CreateMemberData::fromArray($request->validated()));

        return $this->successResponse(
            data: new MemberResource($member),
            message: 'Member created successfully.',
            code: Response::HTTP_CREATED
        );
    }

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

    /**
     * Suspend a member or a staff account (the `{member}` binding accepts any user).
     */
    public function suspend(
        SuspendUserRequest $request,
        User $member,
        SuspendUserAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $user = $action->execute($actor, $member, SuspendUserData::fromArray($request->validated()));

        return $this->successResponse(
            data: $this->userResource($user),
            message: $user->isStaff() ? 'Staff account suspended successfully.' : 'Member suspended successfully.'
        );
    }

    /**
     * Reinstate a suspended member or staff account.
     */
    public function reinstate(
        ReinstateUserRequest $request,
        User $member,
        ReinstateUserAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $reason = trim((string) $request->validated('reason', ''));

        $user = $action->execute($actor, $member, $reason === '' ? null : $reason);

        return $this->successResponse(
            data: $this->userResource($user),
            message: $user->isStaff() ? 'Staff account reinstated successfully.' : 'Member reinstated successfully.'
        );
    }

    private function userResource(User $user): MemberResource|StaffResource
    {
        return $user->isStaff() ? new StaffResource($user) : new MemberResource($user);
    }

    private function ensureMember(User $member): void
    {
        abort_unless($member->user_type === UserType::MEMBER, Response::HTTP_NOT_FOUND);
    }
}
