<?php

declare(strict_types=1);

namespace App\Actions\Payout;

use App\DataTransferObjects\Payout\RequestPayoutAccountChangeData;
use App\Enums\PayoutAccountChangeStatus;
use App\Exceptions\IdenticalPayoutAccountException;
use App\Exceptions\PayoutAccountNotFoundException;
use App\Exceptions\PendingPayoutAccountChangeRequestException;
use App\Models\PayoutBankAccount;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\PaystackService;
use Illuminate\Support\Facades\DB;

final class RequestPayoutAccountChangeAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $member, RequestPayoutAccountChangeData $data): PayoutBankAccountChangeRequest
    {
        /** @var PayoutBankAccount|null $currentAccount */
        $currentAccount = $member->payoutBankAccount;

        if ($currentAccount === null) {
            throw new PayoutAccountNotFoundException(
                'You do not have a payout bank account configured. Please set up your account first before requesting changes.'
            );
        }

        // Check for any existing pending change requests
        $hasPending = $member->payoutBankAccountChangeRequests()
            ->pending()
            ->exists();

        if ($hasPending) {
            throw new PendingPayoutAccountChangeRequestException();
        }

        $targetBankCode = $data->bankCode ?? $currentAccount->bank_code;
        $targetAccountNumber = $data->accountNumber;

        if ($targetBankCode === $currentAccount->bank_code && $targetAccountNumber === $currentAccount->account_number) {
            throw new IdenticalPayoutAccountException();
        }

        // Verify proposed account details via Paystack
        $resolved = $this->paystack->resolveAccountNumber($targetAccountNumber, $targetBankCode);
        $bankName = $this->paystack->findBankName($targetBankCode);

        return DB::transaction(function () use ($member, $currentAccount, $targetBankCode, $targetAccountNumber, $bankName, $resolved, $data): PayoutBankAccountChangeRequest {
            // One bank operation per member at a time
            User::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            // Checked again under the lock: the first check was only to avoid a needless gateway call
            if ($member->payoutBankAccountChangeRequests()->pending()->exists()) {
                throw new PendingPayoutAccountChangeRequestException();
            }

            /** @var PayoutBankAccountChangeRequest $changeRequest */
            $changeRequest = $member->payoutBankAccountChangeRequests()->create([
                'payout_bank_account_id' => $currentAccount->id,
                'current_bank_name' => $currentAccount->bank_name,
                'current_bank_code' => $currentAccount->bank_code,
                'current_account_number' => $currentAccount->account_number,
                'current_account_name' => $currentAccount->account_name,
                'new_bank_name' => $bankName,
                'new_bank_code' => $targetBankCode,
                'new_account_number' => $targetAccountNumber,
                'new_account_name' => (string) $resolved['account_name'],
                'reason' => $data->reason,
                'status' => PayoutAccountChangeStatus::PENDING,
            ]);

            $this->auditLogger->log($member, 'payout_account.change_requested', $changeRequest, [
                'change_request_id' => $changeRequest->id,
                'current_account_number' => $currentAccount->account_number,
                'new_account_number' => $targetAccountNumber,
                'new_bank_code' => $targetBankCode,
                'new_bank_name' => $bankName,
                'reason' => $data->reason,
            ]);

            $this->notifier->notify(
                recipient: $member,
                event: 'payout_account_change_requested',
                category: 'payout',
                title: 'Payout account change requested',
                message: "Your request to update your payout account to {$bankName} has been submitted for review.",
                data: ['change_request_id' => $changeRequest->id],
            );

            return $changeRequest;
        });
    }
}
