<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\InterestPayout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InterestPayout
 */
class InterestPayoutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $year = $this->relationLoaded('config') && $this->config !== null
            ? $this->config->year
            : null;

        return [
            'id'                      => $this->id,
            'interest_config_id'      => $this->interest_config_id,
            'batch_code'              => $year !== null ? sprintf('PB-%d-12', $year) : null,
            'year'                    => $year,
            'member'                  => $this->member ? [
                'id'        => $this->member->id,
                'member_id' => $this->member->member_id,
                'name'      => $this->member->full_name,
            ] : null,
            'savings_amount'          => (float) $this->savings_amount,
            'interest_amount'         => (float) $this->interest_amount,
            'total_payout'            => (float) $this->total_payout,
            'payout_account_snapshot' => $this->payout_account_snapshot,
            'status'                  => $this->status->value,
            'status_label'            => $this->status->label(),
            'failure_reason'          => $this->failure_reason,
            'proof_reference'         => $this->proof_reference,
            'paid_at'                 => $this->paid_at?->toIso8601String(),
        ];
    }
}
