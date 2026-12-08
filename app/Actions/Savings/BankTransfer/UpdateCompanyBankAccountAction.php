<?php

declare(strict_types=1);

namespace App\Actions\Savings\BankTransfer;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CompanyBankAccount;

final class UpdateCompanyBankAccountAction
{
    public function __construct(
        private readonly CompanyBankAccount $bankAccount,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * @param  array{bank_name: string, account_number: string, account_name: string}  $account
     * @return array{bank_name: string, account_number: string, account_name: string}
     */
    public function execute(User $admin, array $account): array
    {
        $previous = $this->bankAccount->get();

        $this->bankAccount->set($account, (string) $admin->getKey());

        $this->auditLogger->log($admin, 'savings.bank_transfer.account_updated', null, [
            'from' => $previous,
            'to' => $this->bankAccount->get(),
        ]);

        return $this->bankAccount->get() ?? $account;
    }
}
