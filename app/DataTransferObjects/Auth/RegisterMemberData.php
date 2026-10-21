<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Auth;

use App\Enums\Gender;

readonly class RegisterMemberData
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $dob,
        public Gender $gender,
        public string $email,
        public string $phone,
        public string $stateOfResidence,
        public string $residentialAddress,
        public string $howHeardAboutUs,
        public ?string $referredBy = null,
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
            dob: (string) $data['dob'],
            gender: Gender::from((string) $data['gender']),
            email: strtolower(trim((string) $data['email'])),
            phone: (string) $data['phone'],
            stateOfResidence: (string) $data['state_of_residence'],
            residentialAddress: trim((string) $data['residential_address']),
            howHeardAboutUs: trim((string) $data['how_heard_about_us']),
            referredBy: isset($data['referred_by']) ? trim((string) $data['referred_by']) : null,
        );
    }
}
