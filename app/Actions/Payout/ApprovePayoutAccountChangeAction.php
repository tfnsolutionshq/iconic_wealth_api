<?php

declare(strict_types=1);

namespace App\Actions\Payout;

use App\Enums\PayoutAccountChangeStatus;
use App\Exceptions\InvalidPayoutAccountChangeRequestStatusException;
use App\Models\PayoutBankAccount;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use Illuminate\Support\Facades\DB;

final class ApprovePayoutAccountChangeAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $admin, PayoutBankAccountChangeRequest $changeRequest): PayoutBankAccountChangeRequest
    {
        return DB::transaction(function () use ($admin, $changeRequest): PayoutBankAccountChangeRequest {
            // One bank operation per member at a time; the status is read under that lock
            User::query()->whereKey($changeRequest->user_id)->lockForUpdate()->firstOrFail();
            $changeRequest = PayoutBankAccountChangeRequest::query()->lockForUpdate()->findOrFail($changeRequest->getKey());

            if (! $changeRequest->isPending()) {
                throw new InvalidPayoutAccountChangeRequestStatusException($changeRequest->status->value);
            }

            // Update or create the member's active payout bank account
            /** @var User $member */
            $member = $changeRequest->user;

            /** @var PayoutBankAccount $account */
            $account = $member->payoutBankAccount()->firstOrNew();
            $account->fill([
                'bank_name' => $changeRequest->new_bank_name,
                'bank_code' => $changeRequest->new_bank_code,
                'account_number' => $changeRequest->new_account_number,
                'account_name' => $changeRequest->new_account_name,
                'currency' => 'NGN',
                'is_active' => true,
                'verified_at' => now(),
            ]);
            $account->forceFill(['set_by_id' => null])->save();
            $member->markSecurityChange();

            // Mark change request approved
            $changeRequest->forceFill([
                'status' => PayoutAccountChangeStatus::APPROVED,
                'reviewed_by_id' => $admin->id,
                'reviewed_at' => now(),
                'payout_bank_account_id' => $account->id,
            ])->save();

            $this->auditLogger->log($admin, 'payout_account.change_approved', $changeRequest, [
                'member_id' => $member->id,
                'change_request_id' => $changeRequest->id,
                'updated_bank_code' => $changeRequest->new_bank_code,
                'updated_account_number' => $changeRequest->new_account_number,
                'updated_account_name' => $changeRequest->new_account_name,
            ]);

            $last4 = substr($changeRequest->new_account_number, -4);
            $this->notifier->notify(
                recipient: $member,
                event: 'payout_account_change_approved',
                category: 'payout',
                title: 'Payout account updated',
                message: "Your payout account change to {$changeRequest->new_bank_name} •••• {$last4} was approved.",
                data: ['change_request_id' => $changeRequest->id],
            );

            return $changeRequest;
        });
    }
}
