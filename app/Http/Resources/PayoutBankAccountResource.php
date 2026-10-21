<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PayoutBankAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read PayoutBankAccount $resource
 */
class PayoutBankAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'bank_name' => $this->bank_name,
            'bank_code' => $this->bank_code,
            'account_number' => $this->account_number,
            'masked_account_number' => $this->maskedAccountNumber(),
            'account_name' => $this->account_name,
            'currency' => $this->currency,
            'is_active' => (bool) $this->is_active,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
