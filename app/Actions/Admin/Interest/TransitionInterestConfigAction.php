<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Enums\NotificationEvent;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Handles workflow state transitions for an interest configuration:
 * submit, approve (creating the payout batch), reject, exception override, and member notifications.
 */
final class TransitionInterestConfigAction
{
    private const CONFIG_RELATIONS = [
        'createdBy:id,first_name,last_name',
        'submittedBy:id,first_name,last_name',
        'reviewedBy:id,first_name,last_name',
        'selectedMembers:id,member_id,first_name,last_name,email',
        'ranges',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
        private readonly CalculateInterestAction $calculator,
    ) {}

    public function submit(User $actor, InterestConfig $interestConfig, ?string $note = null): InterestConfig
    {
        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'This configuration cannot be submitted.');
        abort_if($interestConfig->calculation_run_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Run the calculation before submitting.');

        DB::transaction(function () use ($interestConfig, $actor, $note): void {
            $interestConfig->update([
                'status'          => InterestConfigStatus::SUBMITTED,
                'submitted_by_id' => $actor->id,
                'submitted_at'    => now(),
                'note'            => $note,
            ]);

            $this->auditLogger->log($actor, 'interest.config.submitted', $interestConfig);
        });

        $approvers = User::query()
            ->staff()
            ->active()
            ->where('id', '!=', $actor->id)
            ->get()
            ->filter(fn (User $staff): bool => $staff->can(Permissions::INTEREST_APPROVE));

        foreach ($approvers as $approver) {
            $this->notifier->notify(
                recipient: $approver,
                event: 'interest_submitted',
                category: 'interest',
                title: "Interest {$interestConfig->year} awaiting approval",
                message: "{$actor->full_name} submitted the {$interestConfig->year} interest configuration for approval.",
                data: ['interest_config_id' => $interestConfig->id, 'year' => $interestConfig->year],
            );
        }

        return $interestConfig->fresh(self::CONFIG_RELATIONS);
    }

    public function approve(User $actor, InterestConfig $interestConfig): InterestConfig
    {
        abort_unless($interestConfig->status === InterestConfigStatus::SUBMITTED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only submitted configurations can be approved.');
        abort_if($interestConfig->submitted_by_id === $actor->id, Response::HTTP_FORBIDDEN, 'You cannot approve a configuration you submitted.');
        $this->assertCurrentFormula($interestConfig);

        DB::transaction(function () use ($interestConfig, $actor): void {
            $interestConfig->update([
                'status'         => InterestConfigStatus::APPROVED,
                'reviewed_by_id' => $actor->id,
                'reviewed_at'    => now(),
            ]);

            $this->auditLogger->log($actor, 'interest.config.approved', $interestConfig);
        });

        if ($interestConfig->submittedBy !== null && $interestConfig->submitted_by_id !== $actor->id) {
            $this->notifier->notify(
                recipient: $interestConfig->submittedBy,
                event: 'interest_approved',
                category: 'interest',
                title: "Interest {$interestConfig->year} approved",
                message: "{$actor->full_name} approved the {$interestConfig->year} interest configuration. You can now create the payout batch.",
                data: ['interest_config_id' => $interestConfig->id, 'year' => $interestConfig->year],
            );
        }

        return $interestConfig->fresh(self::CONFIG_RELATIONS);
    }

    /**
     * Generates the Stage 6 payout batch from an approved interest configuration.
     */
    public function createPayoutBatch(User $actor, InterestConfig $interestConfig): InterestConfig
    {
        abort_unless(
            $interestConfig->status === InterestConfigStatus::APPROVED,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Configuration must be approved before creating a payout batch.'
        );

        abort_if(
            $interestConfig->payouts()->exists(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Payout batch has already been created for this configuration.'
        );

        // Forfeiting loses the interest only, so every member with savings is paid
        $entries = $interestConfig->entries()
            ->with('member.payoutBankAccount')
            ->get()
            ->filter(fn (InterestEntry $entry): bool => bccomp((string) $entry->total_contributions, '0', 2) > 0);

        abort_if(
            $entries->isEmpty(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'No members with savings to include in the payout batch.'
        );

        DB::transaction(function () use ($interestConfig, $entries, $actor): void {
            // Re-checked under a lock so two requests cannot both create a batch
            InterestConfig::query()->lockForUpdate()->findOrFail($interestConfig->getKey());

            abort_if(
                $interestConfig->payouts()->lockForUpdate()->exists(),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Payout batch has already been created for this configuration.'
            );

            foreach ($entries as $entry) {
                $account = $entry->member->payoutBankAccount;
                $snapshot = $account
                    ? $account->bank_name.' •••• '.substr($account->account_number, -4)
                    : null;
                $interest = $entry->status === InterestEntryStatus::FORFEITED
                    ? '0.00'
                    : (string) $entry->interest_amount;

                InterestPayout::create([
                    'interest_config_id'      => $interestConfig->id,
                    'interest_entry_id'       => $entry->id,
                    'member_id'               => $entry->member_id,
                    'savings_amount'          => $entry->total_contributions,
                    'interest_amount'         => $interest,
                    'total_payout'            => bcadd((string) $entry->total_contributions, $interest, 2),
                    'status'                  => InterestPayoutStatus::PENDING,
                    'payout_account_snapshot' => $snapshot,
                ]);
            }

            $this->auditLogger->log($actor, 'interest.payout.batch-created', $interestConfig, [
                'year'             => $interestConfig->year,
                'members_in_batch' => $entries->count(),
                'forfeited_count'  => $entries->where('status', InterestEntryStatus::FORFEITED)->count(),
            ]);
        });

        return $interestConfig->fresh(self::CONFIG_RELATIONS)
            ->loadEntryMetrics()
            ->loadBatchMetrics();
    }

    public function reject(User $actor, InterestConfig $interestConfig, string $note): InterestConfig
    {
        abort_unless($interestConfig->status === InterestConfigStatus::SUBMITTED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only submitted configurations can be rejected.');
        abort_if($interestConfig->submitted_by_id === $actor->id, Response::HTTP_FORBIDDEN, 'You cannot reject a configuration you submitted.');

        DB::transaction(function () use ($interestConfig, $actor, $note): void {
            $interestConfig->update([
                'status'         => InterestConfigStatus::REJECTED,
                'reviewed_by_id' => $actor->id,
                'reviewed_at'    => now(),
                'note'           => $note,
            ]);

            $this->auditLogger->log($actor, 'interest.config.rejected', $interestConfig, ['note' => $note]);
        });

        if ($interestConfig->submittedBy !== null && $interestConfig->submitted_by_id !== $actor->id) {
            $this->notifier->notify(
                recipient: $interestConfig->submittedBy,
                event: 'interest_rejected',
                category: 'interest',
                title: "Interest {$interestConfig->year} returned",
                message: "{$actor->full_name} returned the {$interestConfig->year} interest configuration: {$note}",
                data: ['interest_config_id' => $interestConfig->id, 'year' => $interestConfig->year, 'note' => $note],
            );
        }

        return $interestConfig->fresh(self::CONFIG_RELATIONS);
    }

    /**
     * Grants a Super Admin exception on a forfeited entry and recomputes eligible pool shares.
     *
     * @return array{entry: InterestEntry, summary: array<string, mixed>}
     */
    public function grantException(User $actor, InterestConfig $interestConfig, InterestEntry $entry): array
    {
        abort_unless($entry->interest_config_id === $interestConfig->id, Response::HTTP_NOT_FOUND);
        abort_unless($entry->status === InterestEntryStatus::FORFEITED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Entry is not forfeited.');
        abort_unless(
            $interestConfig->isEditable() || $interestConfig->status === InterestConfigStatus::SUBMITTED,
            Response::HTTP_FORBIDDEN,
            'Cannot grant exception at this stage.'
        );

        $this->assertCurrentFormula($interestConfig);

        $interestConfig->loadMissing('ranges');

        DB::transaction(function () use ($entry, $interestConfig, $actor): void {
            $appliedRate = InterestRangeHelper::resolveRateForAmount((string) $entry->total_contributions, $interestConfig);

            $rawInterest = InterestFormula::interest((string) $entry->amount_months, $appliedRate);

            $entry->update([
                'status'                  => InterestEntryStatus::EXCEPTION,
                'applied_rate'            => $appliedRate,
                'interest_amount'         => $this->calculator->applyRounding($rawInterest, $interestConfig->rounding),
                'forfeiture_type'         => null,
                'exception_granted'       => true,
                'exception_granted_by_id' => $actor->id,
            ]);

            $this->calculator->recalculatePoolShares($interestConfig);

            $this->auditLogger->log($actor, 'interest.entry.exception-granted', $entry);
        });

        $refreshedEntry = $entry->fresh('member:id,member_id,first_name,last_name,email');

        return [
            'entry'   => $refreshedEntry,
            'summary' => $this->calculator->buildSummary($interestConfig),
        ];
    }

    /**
     * Notifies eligible/exception and forfeited members once interest is approved (Stage 7).
     *
     * @param  list<string>  $channels
     * @return array{eligible_notified: int, forfeited_notified: int, members_notified_at: string}
     */
    public function notifyMembers(User $actor, InterestConfig $interestConfig, array $channels = ['in_app', 'email']): array
    {
        abort_unless(
            in_array($interestConfig->status, [
                InterestConfigStatus::APPROVED,
                InterestConfigStatus::DISBURSING,
                InterestConfigStatus::COMPLETED,
            ], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'Interest must be approved before notifying members.'
        );

        $sendInApp = in_array('in_app', $channels, true);
        $sendEmail = in_array('email', $channels, true);

        $eligibleCount = 0;
        $forfeitedCount = 0;

        DB::transaction(function () use ($interestConfig, $actor, $channels, $sendInApp, $sendEmail, &$eligibleCount, &$forfeitedCount): void {
            $entries = $interestConfig->entries()->with('member')->get();

            foreach ($entries as $entry) {
                $member = $entry->member;
                if ($member === null) {
                    continue;
                }

                $isEligible = in_array($entry->status, [InterestEntryStatus::ELIGIBLE, InterestEntryStatus::EXCEPTION], true);
                $rateLabel = $entry->applied_rate !== null
                    ? rtrim(rtrim((string) $entry->applied_rate, '0'), '.').'%'
                    : ($interestConfig->rate !== null ? rtrim(rtrim((string) $interestConfig->rate, '0'), '.').'%' : '');

                if ($isEligible) {
                    $interestFormatted = InAppNotifier::formatNaira((string) $entry->interest_amount);
                    $contributionsFormatted = InAppNotifier::formatNaira((string) $entry->total_contributions);
                    $this->notifier->notify(
                        recipient: $member,
                        event: NotificationEvent::YEAR_END_ANNOUNCEMENT->value,
                        category: 'interest',
                        title: "{$interestConfig->year} interest approved",
                        message: "Your {$interestConfig->year} interest of {$interestFormatted}".($rateLabel !== '' ? " (at {$rateLabel})" : '').' has been approved. Savings and interest will be paid on payout day.',
                        data: [
                            'interest_config_id' => $interestConfig->id,
                            'year'               => $interestConfig->year,
                            'interest_amount'    => (string) $entry->interest_amount,
                            'status'             => $entry->status->value,
                        ],
                        settingEvent: NotificationEvent::YEAR_END_ANNOUNCEMENT,
                        dedupeKey: "interest-approved:{$interestConfig->id}:{$member->id}",
                        sendInApp: $sendInApp,
                        sendEmail: $sendEmail,
                        emailDetails: array_filter([
                            'Savings Year'   => (string) $interestConfig->year,
                            'Contributions'  => $contributionsFormatted,
                            'Rate Applied'   => $rateLabel,
                            'Interest'       => $interestFormatted,
                            'Eligibility'    => $entry->status->label(),
                        ], fn (string $v): bool => $v !== ''),
                    );
                    $eligibleCount++;
                } else {
                    $reason = $entry->forfeiture_reason ?: 'Eligibility rule not met.';
                    $contributionsFormatted = InAppNotifier::formatNaira((string) $entry->total_contributions);
                    $this->notifier->notify(
                        recipient: $member,
                        event: NotificationEvent::YEAR_END_ANNOUNCEMENT->value,
                        category: 'interest',
                        title: "{$interestConfig->year} interest update",
                        message: "You did not qualify for {$interestConfig->year} interest ({$reason}). Your total savings remain intact for payout.",
                        data: [
                            'interest_config_id' => $interestConfig->id,
                            'year'               => $interestConfig->year,
                            'forfeiture_reason'  => $reason,
                            'status'             => $entry->status->value,
                        ],
                        settingEvent: NotificationEvent::YEAR_END_ANNOUNCEMENT,
                        dedupeKey: "interest-forfeited:{$interestConfig->id}:{$member->id}",
                        sendInApp: $sendInApp,
                        sendEmail: $sendEmail,
                        emailDetails: [
                            'Savings Year'  => (string) $interestConfig->year,
                            'Contributions' => $contributionsFormatted,
                            'Interest'      => '₦0',
                            'Status'        => $reason,
                        ],
                    );
                    $forfeitedCount++;
                }
            }

            $interestConfig->update(['members_notified_at' => now()]);

            $this->auditLogger->log($actor, 'interest.config.members-notified', $interestConfig, [
                'channels'           => $channels,
                'eligible_notified'  => $eligibleCount,
                'forfeited_notified' => $forfeitedCount,
            ]);
        });

        return [
            'eligible_notified'   => $eligibleCount,
            'forfeited_notified'  => $forfeitedCount,
            'members_notified_at' => $interestConfig->fresh()->members_notified_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }

    /**
     * Figures worked out with an earlier formula must be calculated again before
     * they can be approved or changed.
     */
    private function assertCurrentFormula(InterestConfig $interestConfig): void
    {
        abort_if(
            $interestConfig->entries()->whereNull('amount_months')->exists(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'These figures were calculated with the previous interest formula. Calculate again first (a submitted configuration must be returned before recalculating).'
        );
    }
}
