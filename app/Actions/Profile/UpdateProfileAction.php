<?php

declare(strict_types=1);

namespace App\Actions\Profile;

use App\DataTransferObjects\Profile\UpdateProfileData;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class UpdateProfileAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $user, UpdateProfileData $data): User
    {
        $attributes = array_filter([
            'state_of_residence' => $data->stateOfResidence,
            'residential_address' => $data->residentialAddress,
            'next_of_kin_name' => $data->nextOfKinName,
            'next_of_kin_relationship' => $data->nextOfKinRelationship,
            'next_of_kin_phone' => $data->nextOfKinPhone,
        ], static fn (?string $value): bool => $value !== null);

        if ($attributes === []) {
            return $user;
        }

        return DB::transaction(function () use ($user, $attributes): User {
            $user->forceFill($attributes)->save();

            $this->auditLogger->log(
                actor: $user,
                action: 'profile.updated',
                auditable: $user,
                payload: ['fields' => array_keys($attributes)],
            );

            return $user->fresh();
        });
    }
}
