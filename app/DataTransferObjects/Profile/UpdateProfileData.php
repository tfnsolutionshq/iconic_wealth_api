<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Profile;

readonly class UpdateProfileData
{
    public function __construct(
        public ?string $stateOfResidence = null,
        public ?string $residentialAddress = null,
        public ?string $nextOfKinName = null,
        public ?string $nextOfKinRelationship = null,
        public ?string $nextOfKinPhone = null,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            stateOfResidence: self::stringOrNull($data, 'state_of_residence'),
            residentialAddress: self::stringOrNull($data, 'residential_address'),
            nextOfKinName: self::stringOrNull($data, 'next_of_kin_name'),
            nextOfKinRelationship: self::stringOrNull($data, 'relationship'),
            nextOfKinPhone: self::stringOrNull($data, 'next_of_kin_phone'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function stringOrNull(array $data, string $key): ?string
    {
        return isset($data[$key]) ? trim((string) $data[$key]) : null;
    }
}
