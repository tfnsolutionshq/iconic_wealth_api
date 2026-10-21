<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PayoutBankAccountChangeRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read PayoutBankAccountChangeRequest $resource
 */
class PayoutBankAccountChangeRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'member' => $this->user === null ? null : [
                'id' => $this->user->id,
                'member_id' => $this->user->member_id,
                'full_name' => $this->user->full_name,
                'email' => $this->user->email,
            ],
            'current_account' => [
                'bank_name' => $this->current_bank_name,
                'bank_code' => $this->current_bank_code,
                'account_number' => $this->current_account_number,
                'account_name' => $this->current_account_name,
            ],
            'new_account' => [
                'bank_name' => $this->new_bank_name,
                'bank_code' => $this->new_bank_code,
                'account_number' => $this->new_account_number,
                'account_name' => $this->new_account_name,
            ],
            'reason' => $this->reason,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'reviewed_by' => $this->reviewedBy === null ? null : [
                'id' => $this->reviewedBy->id,
                'full_name' => $this->reviewedBy->full_name,
            ],
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
