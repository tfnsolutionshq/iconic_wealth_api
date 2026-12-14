<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\SavingsCycle;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read SavingsCycle $resource
 */
class SavingsCycleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cycle = $this->resource;

        return [
            'id'                          => $cycle->id,
            'year'                        => $cycle->year,
            'minimum_per_payment'         => (string) $cycle->minimum_per_payment,
            'platform_charge_per_payment' => (string) $cycle->platform_charge_per_payment,
            'mid_year_cutoff_month'       => $cycle->mid_year_cutoff_month,
            'lock_day'                    => $cycle->lock_day,
            'payout_date'                 => $cycle->payout_date?->toDateString(),
            'created_by'                  => $cycle->createdBy === null ? null : [
                'id'        => $cycle->createdBy->id,
                'full_name' => $cycle->createdBy->full_name,
            ],
            'updated_by'                  => $cycle->updatedBy === null ? null : [
                'id'        => $cycle->updatedBy->id,
                'full_name' => $cycle->updatedBy->full_name,
            ],
            'created_at' => $cycle->created_at?->toIso8601String(),
            'updated_at' => $cycle->updated_at?->toIso8601String(),
        ];
    }
}
