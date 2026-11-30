<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsContribution;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read SavingsContribution $resource
 */
class MemberTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $contribution = $this->resource;
        $month = $contribution->savingsMonth;

        $status = match (true) {
            $contribution->status === SavingsContributionStatus::PENDING => 'pending',
            $contribution->status === SavingsContributionStatus::FAILED => 'failed',
            $month?->status === SavingsMonthStatus::DEFAULTED => 'late',
            default => 'successful',
        };

        return [
            'id' => $contribution->id,
            'date' => $contribution->created_at?->toIso8601String(),
            'covers' => $month === null ? 'Savings contribution' : $month->monthName().' contribution',
            'period' => $month?->period,
            'amount' => (string) $contribution->amount,
            'platform_charge' => (string) $contribution->platform_charge,
            'net_amount' => (string) $contribution->net_amount,
            'reference' => $contribution->reference,
            'status' => $status,
            'status_label' => ucfirst($status),
        ];
    }
}
