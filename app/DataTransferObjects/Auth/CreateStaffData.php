<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Auth;

readonly class CreateStaffData
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $email,
        public string $phone,
        public string $password,
        public string $role,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            firstName: trim((string) $data['first_name']),
            lastName: trim((string) $data['last_name']),
            email: strtolower(trim((string) $data['email'])),
            phone: (string) $data['phone'],
            password: (string) $data['password'],
            role: (string) $data['role'],
        );
    }
}
