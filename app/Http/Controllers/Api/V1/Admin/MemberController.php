<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ApproveMemberAction;
use App\Actions\Admin\BuildMemberDetailAction;
use App\Actions\Admin\CreateMemberAction;
use App\Actions\Admin\ReinstateUserAction;
use App\Actions\Admin\RejectMemberAction;
use App\Actions\Admin\SendMemberCredentialsAction;
use App\Actions\Admin\SuspendUserAction;
use App\Actions\Admin\UpdateMemberAction;
use App\DataTransferObjects\Admin\CreateMemberData;
use App\DataTransferObjects\Auth\RejectMemberData;
use App\DataTransferObjects\Auth\SuspendUserData;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveMemberRequest;
use App\Http\Requests\Admin\CreateMemberRequest;
use App\Http\Requests\Admin\ListMembersRequest;
use App\Http\Requests\Admin\ListMemberTransactionsRequest;
use App\Http\Requests\Admin\ReinstateUserRequest;
use App\Http\Requests\Admin\RejectMemberRequest;
use App\Http\Requests\Admin\SendMemberCredentialsRequest;
use App\Http\Requests\Admin\ShowMemberRequest;
use App\Http\Requests\Admin\SuspendUserRequest;
use App\Http\Requests\Admin\UpdateMemberRequest;
use App\Http\Resources\Admin\MemberDetailResource;
use App\Http\Resources\Admin\MemberTransactionResource;
use App\Http\Resources\MemberResource;
use App\Http\Resources\StaffResource;
use App\Models\PayoutBankAccount;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Permissions;
use App\Support\Roles;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class MemberController extends Controller
{
    use ApiResponse;

    private const RECENT_TRANSACTIONS = 5;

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
        AuditLogger $auditLogger,
        BuildMemberDetailAction $detail
    ): JsonResponse {
        $this->ensureMember($member);
        $member->load('referredBy');

        /** @var User $actor */
        $actor = $request->user();
        $this->logView($auditLogger, $actor, $member);

        $year = (int) ($request->validated('year') ?? now()->year);
        $account = $actor->can(Permissions::PAYOUT_ACCOUNT_VIEW_ANY) ? $member->payoutBankAccount : null;

        return $this->successResponse(
            data: new MemberDetailResource($member, [
                'payout_account' => $this->payoutAccount($account),
                'savings_year' => $actor->can(Permissions::SAVINGS_VIEW_ANY)
                    ? $detail->savingsYear($member, $year)
                    : null,
                'recent_transactions' => $actor->can(Permissions::TRANSACTIONS_VIEW_ANY)
                    ? MemberTransactionResource::collection(
                        $member->savingsContributions()
                            ->excludingUnsubmittedTransfers()
                            ->with('savingsMonth')
                            ->latest()
                            ->limit(self::RECENT_TRANSACTIONS)
                            ->get()
                    )->resolve()
                    : null,
            ]),
            message: 'Member retrieved successfully.'
        );
    }

    public function update(
        UpdateMemberRequest $request,
        User $member,
        UpdateMemberAction $action
    ): JsonResponse {
        $this->ensureMember($member);

        /** @var User $actor */
        $actor = $request->user();

        $member = $action->execute($actor, $member, $request->validated());
        $member->load('referredBy');

        return $this->successResponse(
            data: new MemberDetailResource($member, [
                'payout_account' => $this->payoutAccount($member->payoutBankAccount),
            ]),
            message: 'Member details updated successfully.'
        );
    }

    public function sendCredentials(
        SendMemberCredentialsRequest $request,
        User $member,
        SendMemberCredentialsAction $action
    ): JsonResponse {
        $this->ensureMember($member);

        /** @var User $actor */
        $actor = $request->user();
        $requested = (string) $request->validated('action');

        $result = $action->execute($actor, $member, $requested, (string) $request->validated('channel'));

        $message = $requested === 'resend_invite'
            ? 'Login invite sent.'
            : 'Password reset link sent. The old password no longer works.';

        if ($result['failed'] !== []) {
            $message .= ' Delivery by '.implode(' and ', $result['failed']).' failed.';
        }

        return $this->successResponse(data: $result, message: $message);
    }

    public function transactions(
        ListMemberTransactionsRequest $request,
        User $member,
        AuditLogger $auditLogger
    ): JsonResponse {
        $this->ensureMember($member);

        /** @var User $actor */
        $actor = $request->user();
        $this->logView($auditLogger, $actor, $member);

        $validated = $request->validated();
        $status = $validated['status'] ?? null;
        $defaulted = fn (Builder $query): Builder => $query->where('status', SavingsMonthStatus::DEFAULTED->value);

        $transactions = $member->savingsContributions()
            ->excludingUnsubmittedTransfers()
            ->with('savingsMonth')
            ->when($status === 'pending', fn (Builder $query) => $query->where('status', SavingsContributionStatus::PENDING->value))
            ->when($status === 'failed', fn (Builder $query) => $query->where('status', SavingsContributionStatus::FAILED->value))
            ->when($status === 'late', fn (Builder $query) => $query
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->whereHas('savingsMonth', $defaulted))
            ->when($status === 'successful', fn (Builder $query) => $query
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->whereDoesntHave('savingsMonth', $defaulted))
            ->when(isset($validated['from']), fn (Builder $query) => $query->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $query) => $query->whereDate('created_at', '<=', $validated['to']))
            ->when(isset($validated['search']), function (Builder $query) use ($validated): void {
                $like = '%'.trim($validated['search']).'%';

                $query->where(fn (Builder $query) => $query
                    ->where('reference', 'like', $like)
                    ->orWhere('gateway_reference', 'like', $like)
                    ->orWhere('channel', 'like', $like)
                    ->orWhere('amount', 'like', $like));
            })
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: MemberTransactionResource::collection($transactions->items())->resolve(),
            message: 'Member transactions retrieved successfully.',
            meta: [
                'current_page' => $transactions->currentPage(),
                'per_page' => $transactions->perPage(),
                'last_page' => $transactions->lastPage(),
                'total' => $transactions->total(),
            ]
        );
    }

    /**
     * @return array<string, string>|null
     */
    private function payoutAccount(?PayoutBankAccount $account): ?array
    {
        return $account === null ? null : [
            'bank_name' => $account->bank_name,
            'bank_code' => $account->bank_code,
            'account_number_masked' => $account->maskedAccountNumber(),
            'account_number_last_four' => substr($account->account_number, -4),
            'account_name' => $account->account_name,
        ];
    }

    private function logView(AuditLogger $auditLogger, User $actor, User $member): void
    {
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

    public function pendingVerifications(ListMembersRequest $request): JsonResponse
    {
        abort_unless($request->user()?->hasRole(Roles::SUPER_ADMIN), Response::HTTP_FORBIDDEN, 'Only a super administrator can view pending verifications.');

        $validated = $request->validated();
        $status = $validated['status'] ?? null;

        $allowedStatuses = [
            UserStatus::PENDING_EMAIL_VERIFICATION->value,
            UserStatus::PENDING_PROFILE_COMPLETION->value,
        ];

        $members = User::query()
            ->members()
            ->when(
                $status !== null && in_array($status, $allowedStatuses, true),
                fn (Builder $q): Builder => $q->where('status', $status),
                fn (Builder $q): Builder => $q->whereIn('status', $allowedStatuses),
            )
            ->when(isset($validated['search']), function (Builder $query) use ($validated): void {
                $like = '%'.trim((string) $validated['search']).'%';
                $query->where(fn (Builder $q) => $q
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                );
            })
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: MemberResource::collection($members->items())->resolve(),
            message: 'Pending verifications retrieved successfully.',
            meta: [
                'current_page' => $members->currentPage(),
                'per_page'     => $members->perPage(),
                'last_page'    => $members->lastPage(),
                'total'        => $members->total(),
            ]
        );
    }

    public function destroyUnverified(User $member, AuditLogger $auditLogger): JsonResponse
    {
        /** @var User $actor */
        $actor = request()->user();

        abort_unless($actor->hasRole(Roles::SUPER_ADMIN), Response::HTTP_FORBIDDEN, 'Only a super administrator can delete unverified users.');
        $this->ensureMember($member);
        abort_unless(
            in_array($member->status, [
                UserStatus::PENDING_EMAIL_VERIFICATION,
                UserStatus::PENDING_PROFILE_COMPLETION,
            ], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Only users pending email verification or profile completion can be deleted this way.'
        );

        $auditLogger->log($actor, 'member.unverified.deleted', $member, [
            'email'  => $member->email,
            'name'   => $member->full_name,
            'status' => $member->status->value,
            'reason' => 'Deleted by super admin to allow re-registration.',
        ]);

        $member->verificationCodes()->delete();
        $member->delete();

        return $this->successResponse(message: 'User deleted. They can now re-register with the same email.');
    }

    private function ensureMember(User $member): void
    {
        abort_unless($member->user_type === UserType::MEMBER, Response::HTTP_NOT_FOUND);
    }
}
