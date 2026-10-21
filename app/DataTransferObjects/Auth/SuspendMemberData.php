<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Auth;

readonly class SuspendMemberData
{
    public function __construct(
        public string $reason,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(reason: trim((string) $data['reason']));
    }
}
