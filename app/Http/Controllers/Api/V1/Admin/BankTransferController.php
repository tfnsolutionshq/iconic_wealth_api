<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Savings\BankTransfer\ApproveBankTransferAction;
use App\Actions\Savings\BankTransfer\RejectBankTransferAction;
use App\Actions\Savings\BankTransfer\UpdateCompanyBankAccountAction;
use App\Enums\BankTransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListBankTransfersRequest;
use App\Http\Requests\Admin\RejectBankTransferRequest;
use App\Http\Requests\Admin\ReviewBankTransferRequest;
use App\Http\Requests\Admin\UpdateCompanyBankAccountRequest;
use App\Http\Requests\Admin\ViewCompanyBankAccountRequest;
use App\Http\Resources\Admin\AdminBankTransferPaymentResource;
use App\Models\BankTransferPayment;
use App\Services\CompanyBankAccount;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Staff review of members' manual bank transfers, and the company account they pay into.
 */
class BankTransferController extends Controller
{
    use ApiResponse;

    private const RELATIONS = ['member', 'contribution.savingsMonth', 'reviewedBy'];

    public function index(ListBankTransfersRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? 'all';
        $search = trim((string) ($validated['search'] ?? ''));

        // Every filter except the status, so the counts can offer the other statuses too
        $base = BankTransferPayment::query()
            // A transfer shows here once the member confirms they paid, not before
            ->whereIn('status', array_column(BankTransferStatus::reviewStages(), 'value'))
            ->when(isset($validated['from']), fn (Builder $q) => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q) => $q->whereDate('created_at', '<=', $validated['to']))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';

                $q->where(fn (Builder $q) => $q
                    ->where('narration_code', 'like', $like)
                    ->orWhereHas('contribution', fn (Builder $c) => $c->where('reference', 'like', $like))
                    ->orWhereHas('member', fn (Builder $m) => $m
                        ->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('member_id', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone', 'like', $like)));
            });

        $perStatus = (clone $base)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = ['all' => 0];

        foreach (BankTransferStatus::reviewStages() as $case) {
            $counts[$case->value] = (int) ($perStatus[$case->value] ?? 0);
            $counts['all'] += $counts[$case->value];
        }

        $payments = (clone $base)
            ->with(self::RELATIONS)
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: AdminBankTransferPaymentResource::collection($payments->items())->resolve(),
            message: 'Bank transfers retrieved successfully.',
            meta: [
                'current_page' => $payments->currentPage(),
                'per_page' => $payments->perPage(),
                'last_page' => $payments->lastPage(),
                'total' => $payments->total(),
                // How many transfers each status filter would show, for the filter tabs
                'counts' => $counts,
            ],
        );
    }

    public function approve(ReviewBankTransferRequest $request, string $payment, ApproveBankTransferAction $action): JsonResponse
    {
        return $this->respond(
            $action->execute($request->user(), $payment),
            'Bank transfer approved and counted towards the member\'s savings.',
        );
    }

    public function reject(RejectBankTransferRequest $request, string $payment, RejectBankTransferAction $action): JsonResponse
    {
        return $this->respond(
            $action->execute($request->user(), $payment, (string) $request->validated('reason')),
            'Bank transfer rejected.',
        );
    }

    public function showAccount(ViewCompanyBankAccountRequest $request, CompanyBankAccount $account): JsonResponse
    {
        return $this->successResponse(
            data: $account->get(),
            message: 'Company bank account retrieved successfully.',
        );
    }

    public function updateAccount(UpdateCompanyBankAccountRequest $request, UpdateCompanyBankAccountAction $action): JsonResponse
    {
        /** @var array{bank_name: string, account_number: string, account_name: string} $account */
        $account = $request->validated();

        return $this->successResponse(
            data: $action->execute($request->user(), $account),
            message: 'Company bank account updated successfully.',
        );
    }

    private function respond(BankTransferPayment $payment, string $message): JsonResponse
    {
        return $this->successResponse(
            data: (new AdminBankTransferPaymentResource($payment->loadMissing(self::RELATIONS)))->resolve(),
            message: $message,
        );
    }
}
