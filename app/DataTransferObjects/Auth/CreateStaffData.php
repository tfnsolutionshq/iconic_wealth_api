<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Auth;

readonly class CreateStaffData
{
    public function __construct(
        public string $fullName,
        public string $email,
        public string $role,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            fullName: trim((string) $data['full_name']),
            email: strtolower(trim((string) $data['email'])),
            role: (string) $data['role'],
        );
    }
}
