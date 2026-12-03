<?php

declare(strict_types=1);

namespace App\Actions\Payout;

use App\DataTransferObjects\Payout\SetupPayoutBankAccountData;
use App\Exceptions\PayoutAccountAlreadyExistsException;
use App\Models\PayoutBankAccount;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\PaystackService;
use Illuminate\Support\Facades\DB;

final class SetupPayoutBankAccountAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $member, SetupPayoutBankAccountData $data): PayoutBankAccount
    {
        if ($member->payoutBankAccount()->exists()) {
            throw new PayoutAccountAlreadyExistsException();
        }

        // Verify with Paystack to resolve the official account name
        $resolved = $this->paystack->resolveAccountNumber($data->accountNumber, $data->bankCode);
        $bankName = $this->paystack->findBankName($data->bankCode);

        return DB::transaction(function () use ($member, $data, $resolved, $bankName): PayoutBankAccount {
            // One bank operation per member at a time
            User::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            if ($member->payoutBankAccount()->exists()) {
                throw new PayoutAccountAlreadyExistsException();
            }

            /** @var PayoutBankAccount $account */
            $account = $member->payoutBankAccount()->create([
                'bank_name' => $bankName,
                'bank_code' => $data->bankCode,
                'account_number' => $data->accountNumber,
                'account_name' => (string) $resolved['account_name'],
                'currency' => 'NGN',
                'is_active' => true,
                'verified_at' => now(),
            ]);

            // No withdrawal pause here: this is the member's first account, so nothing
            // has changed. Replacing it later goes through a change request, which does pause.

            $this->auditLogger->log($member, 'payout_account.setup', $account, [
                'bank_name' => $account->bank_name,
                'bank_code' => $account->bank_code,
                'account_number' => $account->account_number,
                'account_name' => $account->account_name,
            ]);

            $last4 = substr($account->account_number, -4);
            $this->notifier->notify(
                recipient: $member,
                event: 'payout_account_setup',
                category: 'payout',
                title: 'Payout account linked',
                message: "Your payout account ({$account->bank_name} •••• {$last4}) has been saved.",
                data: ['payout_bank_account_id' => $account->id],
            );

            return $account;
        });
    }
}
