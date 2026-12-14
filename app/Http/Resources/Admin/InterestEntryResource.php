<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Enums\InterestEntryStatus;
use App\Models\InterestEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InterestEntry
 */
class InterestEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isForfeited = $this->status === InterestEntryStatus::FORFEITED;

        return [
            'id'                  => $this->id,
            'member'              => [
                'id'        => $this->member->id,
                'member_id' => $this->member->member_id,
                'name'      => $this->member->full_name,
                'email'     => $this->member->email,
            ],
            'total_contributions' => (float) $this->total_contributions,
            // The savings up to the last interest month, which earn interest and pick the tier
            'interest_contributions' => (float) $this->resource->interestBase(),
            // Interest = amount_months × applied_rate% × interest_days_per_month ÷ interest_days_per_year
            'amount_months'       => $this->amount_months !== null ? (float) $this->amount_months : null,
            'share_percent'       => $isForfeited ? null : round((float) $this->share_percent, 3),
            'applied_rate'        => $this->applied_rate !== null ? (float) $this->applied_rate : null,
            'interest_amount'     => (float) $this->interest_amount,
            'status'              => $this->status->value,
            'status_label'        => $this->status->label(),
            'forfeiture_type'     => $this->forfeiture_type,
            'forfeiture_reason'   => $this->forfeiture_reason,
            'exception_granted'   => $this->exception_granted,
        ];
    }
}
