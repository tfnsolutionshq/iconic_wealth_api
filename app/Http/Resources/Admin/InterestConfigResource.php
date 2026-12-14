<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Actions\Admin\Interest\InterestFormula;
use App\Enums\InterestConfigStatus;
use App\Models\InterestConfig;
use App\Models\InterestConfigRange;
use App\Models\SavingsCycle;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InterestConfig
 */
class InterestConfigResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $progress = self::stageProgress($this->resource);
        $wizardStages = self::wizardProgress($this->resource);

        $hasCalculated = $this->calculation_run_at !== null
            || in_array($this->status, [
                InterestConfigStatus::SUBMITTED,
                InterestConfigStatus::APPROVED,
                InterestConfigStatus::DISBURSING,
                InterestConfigStatus::COMPLETED,
            ], true);

        if ($hasCalculated && ! array_key_exists('eligible_entries_count', $this->resource->getAttributes())) {
            $this->resource->loadEntryMetrics();
        }

        $eligibleMembers = $hasCalculated ? (int) ($this->eligible_entries_count ?? 0) : null;
        $forfeitedMembers = $hasCalculated ? (int) ($this->forfeited_entries_count ?? 0) : null;
        $eligibleContributions = $hasCalculated ? round((float) ($this->eligible_contributions_sum ?? 0), 2) : null;
        $totalInterest = $hasCalculated ? round((float) ($this->eligible_interest_sum ?? 0), 2) : null;

        return [
            'id'                     => $this->id,
            'year'                   => $this->year,
            'savings_start'          => $this->savings_start?->toDateString(),
            'savings_end'            => $this->savings_end?->toDateString(),
            'contribution_close'     => $this->contribution_close?->toDateString(),
            'rate_type'              => $this->rate_type ?? 'fixed',
            'rate'                   => $this->rate !== null ? (float) $this->rate : null,
            'ranges'                 => $this->ranges->map(fn (InterestConfigRange $r): array => [
                'id'          => $r->id,
                'from_amount' => (float) $r->from_amount,
                'to_amount'   => $r->to_amount !== null ? (float) $r->to_amount : null,
                'rate'        => (float) $r->rate,
                'order'       => $r->order,
            ])->values()->all(),
            'rounding'               => $this->rounding,
            'applies_to'             => $this->applies_to,
            'selected_member_ids'    => $this->applies_to === 'selected'
                ? $this->selectedMembers->pluck('id')->values()->all()
                : [],
            'selected_members'       => $this->applies_to === 'selected'
                ? $this->selectedMembers->map(fn (User $m): array => [
                    'id'        => $m->id,
                    'member_id' => $m->member_id,
                    'name'      => $m->full_name,
                    'email'     => $m->email,
                ])->values()->all()
                : [],
            'interest_default_limit' => SavingsCycle::forYear((int) $this->year)?->interest_default_limit,
            ...InterestFormula::settings((int) $this->year),
            'status'                 => $this->status->value,
            'status_label'           => $this->status->label(),
            'eligible_members'       => $eligibleMembers,
            'forfeited_members'      => $forfeitedMembers,
            'eligible_contributions' => $eligibleContributions,
            'total_interest'         => $totalInterest,
            'current_stage'          => $progress['current_stage'],
            'completed_stages'    => $progress['completed_stages'],
            'stages'              => $progress['stages'],
            'wizard_stages'       => $wizardStages,
            'note'                => $this->note,
            'calculation_run_at'  => $this->calculation_run_at?->toIso8601String(),
            'members_notified_at' => $this->members_notified_at?->toIso8601String(),
            'created_by'          => $this->createdBy ? ['id' => $this->createdBy->id, 'name' => $this->createdBy->full_name] : null,
            'submitted_by'        => $this->submittedBy ? ['id' => $this->submittedBy->id, 'name' => $this->submittedBy->full_name] : null,
            'reviewed_by'         => $this->reviewedBy ? ['id' => $this->reviewedBy->id, 'name' => $this->reviewedBy->full_name] : null,
            'submitted_at'        => $this->submitted_at?->toIso8601String(),
            'reviewed_at'         => $this->reviewed_at?->toIso8601String(),
            'created_at'          => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Derives the 5 macro workflow stages for backwards compatibility.
     *
     * @return array{
     *     current_stage: string,
     *     completed_stages: list<string>,
     *     stages: list<array{key: string, label: string, status: string, completed_at: ?string}>
     * }
     */
    public static function stageProgress(InterestConfig $config): array
    {
        $status = $config->status;

        $isSubmittedOrLater = in_array($status, [
            InterestConfigStatus::SUBMITTED,
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $isApprovedOrLater = in_array($status, [
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $isDisbursed = $status === InterestConfigStatus::COMPLETED;
        $isCalculated = $config->calculation_run_at !== null || $isSubmittedOrLater;

        $currentStage = match (true) {
            $isDisbursed => 'completed',
            $isApprovedOrLater => 'disburse',
            $status === InterestConfigStatus::SUBMITTED => 'approve',
            $isCalculated => 'submit',
            default => 'calculate',
        };

        $definitions = [
            ['key' => 'configure', 'label' => 'Configure Rules', 'done' => true, 'completed_at' => $config->created_at?->toIso8601String()],
            ['key' => 'calculate', 'label' => 'Calculate Interest', 'done' => $isCalculated, 'completed_at' => $config->calculation_run_at?->toIso8601String()],
            ['key' => 'submit', 'label' => 'Submit for Approval', 'done' => $isSubmittedOrLater, 'completed_at' => $isSubmittedOrLater ? $config->submitted_at?->toIso8601String() : null],
            ['key' => 'approve', 'label' => 'Approve Configuration', 'done' => $isApprovedOrLater, 'completed_at' => $isApprovedOrLater ? $config->reviewed_at?->toIso8601String() : null],
            ['key' => 'disburse', 'label' => 'Disburse Payouts', 'done' => $isDisbursed, 'completed_at' => $isDisbursed ? $config->updated_at?->toIso8601String() : null],
        ];

        $stages = [];
        $completedStages = [];

        foreach ($definitions as $step) {
            $stepStatus = match (true) {
                $step['done'] => 'completed',
                $step['key'] === $currentStage => 'current',
                default => 'pending',
            };

            if ($step['done']) {
                $completedStages[] = $step['key'];
            }

            $stages[] = [
                'key'          => $step['key'],
                'label'        => $step['label'],
                'status'       => $stepStatus,
                'completed_at' => $step['completed_at'],
            ];
        }

        return [
            'current_stage'    => $currentStage,
            'completed_stages' => $completedStages,
            'stages'           => $stages,
        ];
    }

    /**
     * Derives the 8-stage UI wizard progress matching the admin wizard stepper.
     *
     * @return list<array{step: int, key: string, label: string, status: string, completed_at: ?string}>
     */
    public static function wizardProgress(InterestConfig $config): array
    {
        $status = $config->status;
        $isRejected = $status === InterestConfigStatus::REJECTED;

        $isSubmittedOrLater = in_array($status, [
            InterestConfigStatus::SUBMITTED,
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $isApprovedOrLater = in_array($status, [
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        // Payout stage is completed only once the payout batch rows have actually been created
        $hasPayouts = match (true) {
            array_key_exists('payouts_exists', $config->getAttributes()) => (bool) $config->payouts_exists,
            array_key_exists('payouts_count', $config->getAttributes()) => (int) $config->payouts_count > 0,
            $config->relationLoaded('payouts') => $config->payouts->isNotEmpty(),
            default => $config->payouts()->exists(),
        };

        $isPayoutBatchCreated = $hasPayouts || in_array($status, [
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $isCalculated = $config->calculation_run_at !== null || $isSubmittedOrLater;
        $isNotified = $config->members_notified_at !== null;
        $isCompleted = $status === InterestConfigStatus::COMPLETED;

        $currentKey = match (true) {
            $isRejected => 'rule_configuration',
            ! $isCalculated => 'calculation',
            ! $isSubmittedOrLater => 'review',
            $status === InterestConfigStatus::SUBMITTED => 'approval',
            ! $isPayoutBatchCreated => 'payout',
            ! $isNotified => 'notification',
            ! $isCompleted => 'history',
            default => 'completed',
        };

        $definitions = [
            ['step' => 1, 'key' => 'period_setup', 'label' => 'Period setup', 'done' => true, 'completed_at' => $config->created_at?->toIso8601String()],
            ['step' => 2, 'key' => 'rule_configuration', 'label' => 'Rule configuration', 'done' => ! $isRejected, 'completed_at' => ! $isRejected ? $config->created_at?->toIso8601String() : null],
            ['step' => 3, 'key' => 'calculation', 'label' => 'Calculation', 'done' => $isCalculated, 'completed_at' => $config->calculation_run_at?->toIso8601String()],
            ['step' => 4, 'key' => 'review', 'label' => 'Review', 'done' => $isSubmittedOrLater, 'completed_at' => $isSubmittedOrLater ? $config->submitted_at?->toIso8601String() : null],
            ['step' => 5, 'key' => 'approval', 'label' => 'Approval', 'done' => $isApprovedOrLater, 'completed_at' => $isApprovedOrLater ? $config->reviewed_at?->toIso8601String() : null],
            ['step' => 6, 'key' => 'payout', 'label' => 'Payout', 'done' => $isPayoutBatchCreated, 'completed_at' => $isPayoutBatchCreated ? ($config->reviewed_at?->toIso8601String() ?? $config->updated_at?->toIso8601String()) : null],
            ['step' => 7, 'key' => 'notification', 'label' => 'Notification', 'done' => $isNotified, 'completed_at' => $config->members_notified_at?->toIso8601String()],
            ['step' => 8, 'key' => 'history', 'label' => 'History', 'done' => $isCompleted && $isNotified, 'completed_at' => ($isCompleted && $isNotified) ? $config->updated_at?->toIso8601String() : null],
        ];

        return array_map(fn (array $item): array => [
            'step'         => $item['step'],
            'key'          => $item['key'],
            'label'        => $item['label'],
            'status'       => match (true) {
                $item['done'] => 'completed',
                $item['key'] === $currentKey => 'current',
                default => 'pending',
            },
            'completed_at' => $item['completed_at'],
        ], $definitions);
    }
}
