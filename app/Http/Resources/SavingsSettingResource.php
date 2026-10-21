<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SavingsSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read SavingsSetting $resource
 */
class SavingsSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $setting = $this->resource;

        return [
            'rule' => $setting->rule->value,
            'label' => $setting->rule->label(),
            'description' => $setting->rule->description(),
            'type' => $setting->rule->type()->value,
            'value' => $setting->value,
            'updated_by' => $setting->updatedBy === null ? null : [
                'id' => $setting->updatedBy->id,
                'full_name' => $setting->updatedBy->full_name,
            ],
            'updated_at' => $setting->updated_at?->toIso8601String(),
        ];
    }
}
