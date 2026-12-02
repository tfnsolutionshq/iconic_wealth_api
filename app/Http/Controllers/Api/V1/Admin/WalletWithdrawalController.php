<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Wallet\ApplyTransferStatusAction;
use App\Actions\Wallet\ApproveWithdrawalAction;
use App\Actions\Wallet\RejectWithdrawalAction;
use App\Actions\Wallet\ReleaseWithdrawalAction;
use App\Actions\Wallet\SendReleaseCodeAction;
use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListWalletWithdrawalsRequest;
use App\Http\Requests\Admin\ManageWithdrawalRequest;
use App\Http\Requests\Admin\RejectWithdrawalRequest;
use App\Http\Requests\Admin\ReleaseWithdrawalRequest;
use App\Http\Requests\Admin\SendReleaseCodeRequest;
use App\Http\Resources\Admin\WalletWithdrawalResource;
use App\Models\WithdrawalRequest;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class WalletWithdrawalController extends Controller
{
    use ApiResponse;

    private const RELATIONS = ['member', 'walletTransaction', 'reviewedBy', 'releasedBy'];

    public function index(ListWalletWithdrawalsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        // Everything by default, so a rejected or paid request stays visible
        $status = $validated['status'] ?? 'all';
        $search = trim((string) ($validated['search'] ?? ''));

        // Every filter except the status, so the counts can offer the other statuses too
        $base = WithdrawalRequest::query()
            ->when(isset($validated['needs_attention']), fn (Builder $q) => $q->where('needs_attention', $request->boolean('needs_attention')))
            ->when(isset($validated['from']), fn (Builder $q) => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q) => $q->whereDate('created_at', '<=', $validated['to']))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';

                $q->where(fn (Builder $q) => $q
                    ->where('transfer_reference', 'like', $like)
                    ->orWhere('account_number', 'like', $like)
                    ->orWhere('account_name', 'like', $like)
                    ->orWhere('bank_name', 'like', $like)
                    ->orWhereHas('walletTransaction', fn (Builder $t) => $t->where('reference', 'like', $like))
                    ->orWhereHas('member', fn (Builder $m) => $m
                        ->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('member_id', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone', 'like', $like)));
            });

        $perStatus = (clone $base)
            ->selectRaw('status, COUNT(*) as total, COALESCE(SUM(amount), 0) as amount_total')
            ->groupBy('status')
            ->get()
            ->keyBy(fn ($row) => $row->status instanceof WithdrawalStatus ? $row->status->value : (string) $row->status);

        $counts = ['all' => 0, 'open' => 0];
        // Money totals as strings, never floats, for the same filters as the counts
        $amounts = ['all' => '0.00', 'open' => '0.00'];

        foreach (WithdrawalStatus::cases() as $case) {
            $row = $perStatus->get($case->value);
            $counts[$case->value] = (int) ($row?->total ?? 0);
            $amounts[$case->value] = bcadd((string) ($row?->amount_total ?? '0'), '0', 2);
            $counts['all'] += $counts[$case->value];
            $amounts['all'] = bcadd($amounts['all'], $amounts[$case->value], 2);
        }

        foreach (WithdrawalStatus::open() as $case) {
            $counts['open'] += $counts[$case->value];
            $amounts['open'] = bcadd($amounts['open'], $amounts[$case->value], 2);
        }

        $withdrawals = (clone $base)
            ->with(self::RELATIONS)
            ->when($status === 'open', fn (Builder $q) => $q->whereIn('status', array_column(WithdrawalStatus::open(), 'value')))
            ->when(! in_array($status, ['all', 'open'], true), fn (Builder $q) => $q->where('status', $status))
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: WalletWithdrawalResource::collection($withdrawals->items())->resolve(),
            message: 'Withdrawal requests retrieved successfully.',
            meta: [
                'current_page' => $withdrawals->currentPage(),
                'per_page' => $withdrawals->perPage(),
                'last_page' => $withdrawals->lastPage(),
                'total' => $withdrawals->total(),
                // How many requests each filter would show, for the filter tabs
                'counts' => $counts,
                // The money behind each count: total amount per status, plus all and open
                'amounts' => $amounts,
            ],
        );
    }

    public function show(ManageWithdrawalRequest $request, WithdrawalRequest $withdrawal): JsonResponse
    {
        return $this->respond($withdrawal, 'Withdrawal retrieved successfully.');
    }

    public function approve(
        ManageWithdrawalRequest $request,
        WithdrawalRequest $withdrawal,
        ApproveWithdrawalAction $action
    ): JsonResponse {
        return $this->respond(
            $action->execute($request->user(), $withdrawal),
            'Withdrawal approved. A super administrator must now release it.',
        );
    }

    public function reject(
        RejectWithdrawalRequest $request,
        WithdrawalRequest $withdrawal,
        RejectWithdrawalAction $action
    ): JsonResponse {
        return $this->respond(
            $action->execute($request->user(), $withdrawal, $request->validated('reason')),
            'Withdrawal rejected.',
        );
    }

    public function releaseCode(
        SendReleaseCodeRequest $request,
        WithdrawalRequest $withdrawal,
        SendReleaseCodeAction $action
    ): JsonResponse {
        $expiresAt = $action->execute($request->user(), $withdrawal, (string) $request->validated('password'));

        return $this->successResponse(
            data: ['expires_at' => $expiresAt->toIso8601String()],
            message: 'A release code has been sent to your email.',
        );
    }

    public function release(
        ReleaseWithdrawalRequest $request,
        WithdrawalRequest $withdrawal,
        ReleaseWithdrawalAction $action
    ): JsonResponse {
        $withdrawal = $action->execute($request->user(), $withdrawal, (string) $request->validated('code'));

        return $this->respond($withdrawal, match ($withdrawal->status) {
            WithdrawalStatus::PAID => 'The transfer was successful.',
            WithdrawalStatus::PROCESSING => 'The transfer is being processed. Its status will update once Paystack confirms it.',
            default => 'The transfer was not completed.',
        });
    }

    public function verify(
        ManageWithdrawalRequest $request,
        WithdrawalRequest $withdrawal,
        ApplyTransferStatusAction $action
    ): JsonResponse {
        if ($withdrawal->transfer_reference === null) {
            throw WithdrawalException::noTransfer();
        }

        return $this->respond($action->execute($withdrawal, 'admin'), 'Transfer status checked with Paystack.');
    }

    private function respond(WithdrawalRequest $withdrawal, string $message): JsonResponse
    {
        return $this->successResponse(
            data: (new WalletWithdrawalResource($withdrawal->load(self::RELATIONS)))->resolve(),
            message: $message,
        );
    }
}
