<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'member_id' => $this->member_id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->full_name,
            'dob' => $this->dob?->toDateString(),
            'gender' => $this->gender?->value,
            'email' => $this->email,
            'phone' => $this->phone,
            'state_of_residence' => $this->state_of_residence,
            'residential_address' => $this->residential_address,
            'how_heard_about_us' => $this->how_heard_about_us,
            'referred_by' => $this->whenLoaded('referredBy', fn (): ?array => $this->referredBy === null ? null : [
                'id' => $this->referredBy->id,
                'member_id' => $this->referredBy->member_id,
                'full_name' => $this->referredBy->full_name,
            ]),
            'next_of_kin' => [
                'name' => $this->next_of_kin_name,
                'relationship' => $this->next_of_kin_relationship,
                'phone' => $this->next_of_kin_phone,
            ],
            'status' => $this->status->value,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'suspension_reason' => $this->suspension_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
