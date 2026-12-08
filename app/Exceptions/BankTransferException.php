<?php

declare(strict_types=1);

namespace App\Exceptions;

class BankTransferException extends DomainException
{
    public static function accountNotConfigured(): self
    {
        return new self(
            'Bank transfer is not available right now. Please pay another way or try again later.',
            422,
            'bank_transfer_unavailable',
        );
    }

    public static function notFound(): self
    {
        return new self('The requested bank transfer was not found.', 404, 'bank_transfer_not_found');
    }

    public static function invalidStatus(string $action, string $status): self
    {
        return new self(
            "This bank transfer cannot be {$action} because it is {$status}.",
            422,
            'invalid_bank_transfer_status',
        );
    }

    public static function contributionNotPending(): self
    {
        return new self(
            'The savings contribution for this transfer has already been settled.',
            409,
            'bank_transfer_contribution_settled',
        );
    }
}
