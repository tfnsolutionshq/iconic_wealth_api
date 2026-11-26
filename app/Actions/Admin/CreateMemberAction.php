<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Admin\CreateMemberData;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MemberIdGenerator;
use App\Services\PhoneNumberNormalizer;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateMemberAction
{
    public function __construct(
        private readonly MemberIdGenerator $memberIds,
        private readonly PhoneNumberNormalizer $phones,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, CreateMemberData $data): User
    {
        $referrer = $this->resolveReferrer($data->referredBy);

        return DB::transaction(function () use ($actor, $data, $referrer): User {
            $member = User::query()->create([
                'member_id'               => $this->memberIds->generate(),
                'user_type'               => UserType::MEMBER,
                'status'                  => UserStatus::ACTIVE,
                'first_name'              => $data->firstName,
                'last_name'               => $data->lastName,
                'dob'                     => $data->dob,
                'gender'                  => $data->gender,
                'email'                   => $data->email,
                'phone'                   => $data->phone,
                'email_verified_at'       => now(),
                'state_of_residence'      => $data->stateOfResidence,
                'residential_address'     => $data->residentialAddress,
                'how_heard_about_us'      => $data->howHeardAboutUs,
                'referred_by_id'          => $referrer?->getKey(),
                'next_of_kin_name'        => $data->nextOfKinName,
                'next_of_kin_relationship' => $data->nextOfKinRelationship,
                'next_of_kin_phone'       => $data->nextOfKinPhone,
                'password'                => $data->password,
                'approved_by_id'          => $actor->getKey(),
                'approved_at'             => now(),
            ]);

            $member->assignRole(Roles::MEMBER);

            $this->auditLogger->log(
                actor: $actor,
                action: 'member.created',
                auditable: $member,
                payload: ['member_id' => $member->member_id],
            );

            return $member->fresh();
        });
    }

    private function resolveReferrer(?string $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        $referrer = User::query()
            ->members()
            ->active()
            ->where('member_id', strtoupper($value))
            ->first();

        if ($referrer === null && $this->phones->looksLikePhone($value) && $this->phones->isValid($value)) {
            $referrer = User::query()
                ->members()
                ->active()
                ->where('phone', $this->phones->normalize($value))
                ->first();
        }

        if ($referrer === null) {
            throw ValidationException::withMessages([
                'referred_by' => ['The referral member ID or phone number does not belong to an active member.'],
            ]);
        }

        return $referrer;
    }
}
