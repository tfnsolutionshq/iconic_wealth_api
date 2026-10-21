<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Payout;

final class SetupPayoutBankAccountData
{
    public function __construct(
        public readonly string $bankCode,
        public readonly string $accountNumber,
    ) {
    }

    /**
     * @param  array{bank_code: string, account_number: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            bankCode: trim((string) $data['bank_code']),
            accountNumber: trim((string) $data['account_number']),
        );
    }
}
