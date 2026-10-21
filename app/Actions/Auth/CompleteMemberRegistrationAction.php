<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\DataTransferObjects\Auth\CompleteMemberRegistrationData;
use App\Enums\UserStatus;
use App\Exceptions\RegistrationStepException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CompleteMemberRegistrationAction
{
    public function execute(User $user, CompleteMemberRegistrationData $data): User
    {
        if ($user->status !== UserStatus::PENDING_PROFILE_COMPLETION) {
            throw new RegistrationStepException('Your email must be verified before completing registration.');
        }

        return DB::transaction(function () use ($user, $data): User {
            $user->forceFill([
                'next_of_kin_name' => $data->nextOfKinName,
                'next_of_kin_relationship' => $data->nextOfKinRelationship,
                'next_of_kin_phone' => $data->nextOfKinPhone,
                'password' => $data->password,
                'status' => UserStatus::PENDING_APPROVAL,
            ])->save();

            $user->tokens()->delete();

            return $user->fresh();
        });
    }
}
