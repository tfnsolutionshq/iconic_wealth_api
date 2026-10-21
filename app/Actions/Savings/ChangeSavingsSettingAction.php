<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\DataTransferObjects\Savings\ChangeSavingsSettingData;
use App\Enums\SavingsSettingChangeStatus;
use App\Exceptions\PendingChangeRequestExistsException;
use App\Models\SavingsSetting;
use App\Models\SavingsSettingChangeRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;

/**
 * Applies a savings rule change.
 *
 * A super administrator changes the rule immediately (recorded as an already
 * approved change request for the audit trail). Any other role submits a
 * request that stays pending until a super administrator reviews it.
 */
final class ChangeSavingsSettingAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $actor, ChangeSavingsSettingData $data): SavingsSettingChangeRequest
    {
        return DB::transaction(function () use ($actor, $data): SavingsSettingChangeRequest {
            $setting = SavingsSetting::query()
                ->where('rule', $data->rule->value)
                ->lockForUpdate()
                ->first();

            if ($actor->hasRole(Roles::SUPER_ADMIN)) {
                return $this->applyImmediately($actor, $setting, $data);
            }

            return $this->queueForApproval($actor, $setting, $data);
        });
    }

    private function applyImmediately(
        User $actor,
        ?SavingsSetting $setting,
        ChangeSavingsSettingData $data
    ): SavingsSettingChangeRequest {
        $previousValue = $setting?->value;

        $this->persistValue($actor, $setting, $data);

        $changeRequest = SavingsSettingChangeRequest::query()->create([
            'rule' => $data->rule,
            'current_value' => $previousValue,
            'proposed_value' => $data->proposedValue,
            'reason' => $data->reason,
            'status' => SavingsSettingChangeStatus::APPROVED,
            'requested_by_id' => $actor->getKey(),
            'reviewed_by_id' => $actor->getKey(),
            'reviewed_at' => now(),
            'decision_reason' => 'Applied directly by a super administrator.',
        ]);

        $this->auditLogger->log(
            actor: $actor,
            action: 'savings-setting.updated',
            auditable: $changeRequest,
            payload: [
                'rule' => $data->rule->value,
                'previous_value' => $previousValue,
                'new_value' => $data->proposedValue,
            ],
        );

        return $changeRequest->load(['requestedBy', 'reviewedBy']);
    }

    private function queueForApproval(
        User $actor,
        ?SavingsSetting $setting,
        ChangeSavingsSettingData $data
    ): SavingsSettingChangeRequest {
        $pendingExists = SavingsSettingChangeRequest::query()
            ->pending()
            ->where('rule', $data->rule->value)
            ->lockForUpdate()
            ->first();

        if ($pendingExists !== null) {
            throw new PendingChangeRequestExistsException($data->rule);
        }

        $changeRequest = SavingsSettingChangeRequest::query()->create([
            'rule' => $data->rule,
            'current_value' => $setting?->value,
            'proposed_value' => $data->proposedValue,
            'reason' => $data->reason,
            'status' => SavingsSettingChangeStatus::PENDING,
            'requested_by_id' => $actor->getKey(),
        ]);

        $this->auditLogger->log(
            actor: $actor,
            action: 'savings-setting.change-requested',
            auditable: $changeRequest,
            payload: [
                'rule' => $data->rule->value,
                'proposed_value' => $data->proposedValue,
            ],
        );

        return $changeRequest->load(['requestedBy', 'reviewedBy']);
    }

    private function persistValue(
        User $actor,
        ?SavingsSetting $setting,
        ChangeSavingsSettingData $data
    ): void {
        if ($setting === null) {
            SavingsSetting::query()->create([
                'rule' => $data->rule,
                'value' => $data->proposedValue,
                'updated_by_id' => $actor->getKey(),
            ]);

            return;
        }

        $setting->forceFill([
            'value' => $data->proposedValue,
            'updated_by_id' => $actor->getKey(),
        ])->save();
    }
}
