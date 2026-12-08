<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SavingsContribution;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read SavingsContribution $resource
 */
class SavingsContributionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $contribution = $this->resource;

        return [
            'id' => $contribution->id,
            'parent_id' => $contribution->parent_id,
            'reference' => $contribution->reference,
            'amount' => $contribution->amount,
            'platform_charge' => $contribution->platform_charge,
            'net_amount' => $contribution->net_amount,
            'channel' => $contribution->channel,
            'status' => $contribution->status->value,
            'status_label' => $contribution->status->label(),
            'gateway_reference' => $contribution->gateway_reference,
            'confirmed_at' => $contribution->confirmed_at?->toIso8601String(),
            // Only on lists that load it. Null for a payment made through Paystack.
            'bank_transfer' => $this->whenLoaded('bankTransfer', fn (): ?array => $contribution->bankTransfer === null ? null : [
                'id' => $contribution->bankTransfer->id,
                'narration_code' => $contribution->bankTransfer->narration_code,
                'status' => $contribution->bankTransfer->status->value,
                'status_label' => $contribution->bankTransfer->status->label(),
            ]),
            'savings_month' => $contribution->savingsMonth === null ? null : [
                'id' => $contribution->savingsMonth->id,
                'period' => $contribution->savingsMonth->period,
                'month_name' => $contribution->savingsMonth->monthName(),
                'status' => $contribution->savingsMonth->status->value,
            ],
            'created_at' => $contribution->created_at?->toIso8601String(),
        ];
    }
}
