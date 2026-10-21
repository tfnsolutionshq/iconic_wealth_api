<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Auth;

readonly class CompleteMemberRegistrationData
{
    public function __construct(
        public string $nextOfKinName,
        public string $nextOfKinRelationship,
        public string $nextOfKinPhone,
        public string $password,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            nextOfKinName: trim((string) $data['next_of_kin_name']),
            nextOfKinRelationship: trim((string) $data['relationship']),
            nextOfKinPhone: (string) $data['next_of_kin_phone'],
            password: (string) $data['password'],
        );
    }
}
