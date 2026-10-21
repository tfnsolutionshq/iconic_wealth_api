<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsSettingChangeStatus;
use App\Exceptions\InvalidChangeRequestStatusException;
use App\Models\SavingsSetting;
use App\Models\SavingsSettingChangeRequest;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class ApproveSavingsSettingChangeAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, SavingsSettingChangeRequest $changeRequest): SavingsSettingChangeRequest
    {
        if (! $changeRequest->isPending()) {
            throw new InvalidChangeRequestStatusException('Only pending change requests can be approved.');
        }

        return DB::transaction(function () use ($actor, $changeRequest): SavingsSettingChangeRequest {
            $setting = SavingsSetting::query()
                ->where('rule', $changeRequest->rule->value)
                ->lockForUpdate()
                ->first();

            if ($setting === null) {
                SavingsSetting::query()->create([
                    'rule' => $changeRequest->rule,
                    'value' => $changeRequest->proposed_value,
                    'updated_by_id' => $actor->getKey(),
                ]);
            } else {
                $setting->forceFill([
                    'value' => $changeRequest->proposed_value,
                    'updated_by_id' => $actor->getKey(),
                ])->save();
            }

            $changeRequest->forceFill([
                'status' => SavingsSettingChangeStatus::APPROVED,
                'reviewed_by_id' => $actor->getKey(),
                'reviewed_at' => now(),
            ])->save();

            $this->auditLogger->log(
                actor: $actor,
                action: 'savings-setting.change-approved',
                auditable: $changeRequest,
                payload: [
                    'rule' => $changeRequest->rule->value,
                    'previous_value' => $changeRequest->current_value,
                    'new_value' => $changeRequest->proposed_value,
                ],
            );

            return $changeRequest->fresh()->load(['requestedBy', 'reviewedBy']);
        });
    }
}
