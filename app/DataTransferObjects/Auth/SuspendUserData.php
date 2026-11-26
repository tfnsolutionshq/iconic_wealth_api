<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Auth;

readonly class SuspendUserData
{
    public function __construct(
        public ?string $reason = null,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : '';

        return new self(reason: $reason === '' ? null : $reason);
    }
}
