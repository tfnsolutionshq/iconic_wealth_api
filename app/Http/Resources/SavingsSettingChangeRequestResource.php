<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SavingsSettingChangeRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read SavingsSettingChangeRequest $resource
 */
class SavingsSettingChangeRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rule' => $this->rule->value,
            'rule_label' => $this->rule->label(),
            'current_value' => $this->current_value,
            'proposed_value' => $this->proposed_value,
            'reason' => $this->reason,
            'status' => $this->status->value,
            'requested_by' => $this->requestedBy === null ? null : [
                'id' => $this->requestedBy->id,
                'full_name' => $this->requestedBy->full_name,
            ],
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
