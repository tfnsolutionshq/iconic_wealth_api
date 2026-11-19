<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Enums\InterestConfigStatus;
use App\Models\InterestConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InterestConfig
 */
class PayoutBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $failedCount = (int) ($this->failed_count ?? 0);
        [$batchStatus, $batchStatusLabel] = self::resolveStatus($this->status, $failedCount);

        $preparer = $this->submittedBy ?? $this->createdBy;

        return [
            'id'                 => $this->id,
            'interest_config_id' => $this->id,
            'batch_code'         => sprintf('PB-%d-12', $this->year),
            'year'               => $this->year,
            'disbursement'       => 'December '.$this->year,
            'members_count'      => (int) ($this->payouts_count ?? 0),
            'total_savings'      => round((float) ($this->total_savings ?? 0), 2),
            'total_interest'     => round((float) ($this->total_interest ?? 0), 2),
            'total_payout'       => round((float) ($this->total_payout ?? 0), 2),
            'paid_count'         => (int) ($this->paid_count ?? 0),
            'failed_count'       => $failedCount,
            'pending_count'      => (int) ($this->pending_count ?? 0),
            'status'             => $batchStatus,
            'status_label'       => $batchStatusLabel,
            'prepared_by'        => $preparer ? ['id' => $preparer->id, 'name' => $preparer->full_name] : null,
            'approved_by'        => $this->reviewedBy ? ['id' => $this->reviewedBy->id, 'name' => $this->reviewedBy->full_name] : null,
            'reviewed_at'        => $this->reviewed_at?->toIso8601String(),
            'created_at'         => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Maps config workflow state + failed payout count to the Payouts screen batch status.
     *
     * @return array{0: string, 1: string}
     */
    public static function resolveStatus(InterestConfigStatus $configStatus, int $failedCount): array
    {
        return match (true) {
            $configStatus === InterestConfigStatus::COMPLETED => ['completed', 'Completed'],
            $configStatus === InterestConfigStatus::REJECTED => ['returned', 'Returned to maker'],
            $configStatus === InterestConfigStatus::DISBURSING && $failedCount > 0 => ['partial', 'Partial'],
            $configStatus === InterestConfigStatus::DISBURSING => ['processing', 'Processing'],
            default => ['awaiting_approval', 'Awaiting approval'],
        };
    }
}
