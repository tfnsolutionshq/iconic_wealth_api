<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Enums\InterestEntryStatus;
use App\Models\InterestEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One member's calculation line. Figures come from the payout once the batch
 * exists, and from the calculation entry before that.
 *
 * @mixin InterestEntry
 */
class InterestYearMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payout = $this->payout;
        $savings = (string) ($payout?->savings_amount ?? $this->total_contributions);
        $interest = (string) ($payout?->interest_amount ?? $this->interest_amount);

        // Forfeited members are not paid, so they have no total before or after batching
        $total = $payout !== null
            ? (string) $payout->total_payout
            : ($this->status === InterestEntryStatus::FORFEITED ? null : bcadd($savings, $interest, 2));

        return [
            'id' => $this->id,
            'member' => $this->member === null ? null : [
                'id' => $this->member->id,
                'member_id' => $this->member->member_id,
                'name' => $this->member->full_name,
            ],
            'savings_amount' => $savings,
            'interest_amount' => $interest,
            'total_payout' => $total,
            'eligibility' => $this->status->value,
            'eligibility_label' => $this->status->label(),
            'forfeiture_reason' => $this->forfeiture_reason,
            'payout_id' => $payout?->id,
            'payout_status' => $payout?->status->value,
            'payout_status_label' => $payout?->status->label(),
            'failure_reason' => $payout?->failure_reason,
        ];
    }
}
