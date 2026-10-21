<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Savings;

use App\Enums\SavingsRule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Savings\ListSavingsSettingsRequest;
use App\Http\Resources\SavingsSettingResource;
use App\Models\SavingsSetting;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class SavingsSettingsController extends Controller
{
    use ApiResponse;

    public function index(ListSavingsSettingsRequest $request): JsonResponse
    {
        $settings = SavingsSetting::query()
            ->with('updatedBy')
            ->get()
            ->keyBy(fn (SavingsSetting $setting): string => $setting->rule->value);

        $data = [];

        foreach (SavingsRule::cases() as $rule) {
            $setting = $settings->get($rule->value) ?? new SavingsSetting([
                'rule' => $rule->value,
                'value' => $rule->default(),
            ]);

            $data[$rule->value] = (new SavingsSettingResource($setting))->resolve();
        }

        return $this->successResponse(
            data: $data,
            message: 'Savings settings retrieved successfully.'
        );
    }
}
