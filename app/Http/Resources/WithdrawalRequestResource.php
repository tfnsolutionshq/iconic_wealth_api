<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\WithdrawalRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A withdrawal as its owner sees it.
 *
 * @property-read WithdrawalRequest $resource
 */
class WithdrawalRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $withdrawal = $this->resource;

        return [
            'id' => $withdrawal->id,
            'reference' => $withdrawal->walletTransaction?->reference,
            'amount' => $withdrawal->amount,
            'fee' => $withdrawal->fee,
            'total' => $withdrawal->total(),
            'status' => $withdrawal->status->value,
            'status_label' => $withdrawal->status->label(),
            'note' => $withdrawal->note,
            'destination' => [
                'bank_name' => $withdrawal->bank_name,
                'account_number_masked' => $withdrawal->maskedAccountNumber(),
                'account_name' => $withdrawal->account_name,
            ],
            'rejection_reason' => $withdrawal->rejection_reason,
            'paid_at' => $withdrawal->paid_at?->toIso8601String(),
            'created_at' => $withdrawal->created_at?->toIso8601String(),
        ];
    }
}
