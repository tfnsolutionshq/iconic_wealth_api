<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsSettingChangeStatus;
use App\Exceptions\InvalidChangeRequestStatusException;
use App\Models\SavingsSettingChangeRequest;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class RejectSavingsSettingChangeAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(
        User $actor,
        SavingsSettingChangeRequest $changeRequest,
        string $reason
    ): SavingsSettingChangeRequest {
        if (! $changeRequest->isPending()) {
            throw new InvalidChangeRequestStatusException('Only pending change requests can be rejected.');
        }

        $reason = trim($reason);

        return DB::transaction(function () use ($actor, $changeRequest, $reason): SavingsSettingChangeRequest {
            $changeRequest->forceFill([
                'status' => SavingsSettingChangeStatus::REJECTED,
                'reviewed_by_id' => $actor->getKey(),
                'reviewed_at' => now(),
                'decision_reason' => $reason,
            ])->save();

            $this->auditLogger->log(
                actor: $actor,
                action: 'savings-setting.change-rejected',
                auditable: $changeRequest,
                payload: [
                    'rule' => $changeRequest->rule->value,
                    'reason' => $reason,
                ],
            );

            return $changeRequest->fresh()->load(['requestedBy', 'reviewedBy']);
        });
    }
}
