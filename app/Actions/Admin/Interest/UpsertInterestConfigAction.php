<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestPayoutStatus;
use App\Models\InterestConfig;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creates or updates an annual interest configuration with validated rate tiers and scope.
 */
final class UpsertInterestConfigAction
{
    private const CONFIG_RELATIONS = [
        'createdBy:id,first_name,last_name',
        'submittedBy:id,first_name,last_name',
        'reviewedBy:id,first_name,last_name',
        'selectedMembers:id,member_id,first_name,last_name,email',
        'ranges',
    ];

    public function __construct(private readonly AuditLogger $auditLogger) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): InterestConfig
    {
        $rateType = $data['rate_type'] ?? (! empty($data['ranges']) ? 'range' : 'fixed');
        $data['rate_type'] = $rateType;

        if ($rateType === 'fixed') {
            abort_if(empty($data['rate']), Response::HTTP_UNPROCESSABLE_ENTITY, 'The rate field is required when rate type is fixed.');
        } else {
            InterestRangeHelper::validateRanges($data['ranges'] ?? []);
        }

        $rangesData = $data['ranges'] ?? [];
        $memberIds = $data['member_ids'] ?? [];
        unset($data['ranges'], $data['member_ids']);

        $config = DB::transaction(function () use ($data, $rangesData, $memberIds, $actor): InterestConfig {
            $config = InterestConfig::create([
                ...$data,
                'status'        => InterestConfigStatus::DRAFT,
                'created_by_id' => $actor->id,
            ]);

            if ($config->rate_type === 'range' && ! empty($rangesData)) {
                $this->replaceRanges($config, $rangesData);
            }

            if ($config->applies_to === 'selected' && ! empty($memberIds)) {
                $config->selectedMembers()->sync($memberIds);
            }

            $this->auditLogger->log($actor, 'interest.config.created', $config, ['year' => $config->year]);

            return $config;
        });

        return $config->load(self::CONFIG_RELATIONS);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, InterestConfig $interestConfig, array $data): InterestConfig
    {
        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'This configuration can no longer be edited.');

        $appliesRateType = $data['rate_type'] ?? $interestConfig->rate_type ?? 'fixed';
        if (isset($data['ranges']) && ! isset($data['rate_type'])) {
            $appliesRateType = 'range';
            $data['rate_type'] = 'range';
        }

        if ($appliesRateType === 'fixed' && array_key_exists('rate', $data)) {
            abort_if(empty($data['rate']), Response::HTTP_UNPROCESSABLE_ENTITY, 'The rate field is required when rate type is fixed.');
        } elseif ($appliesRateType === 'range' && array_key_exists('ranges', $data)) {
            InterestRangeHelper::validateRanges($data['ranges'] ?? []);
        }

        $hasRanges = array_key_exists('ranges', $data);
        $rangesData = $data['ranges'] ?? [];
        $hasMemberIds = array_key_exists('member_ids', $data);
        $memberIds = $data['member_ids'] ?? [];
        unset($data['ranges'], $data['member_ids']);

        $ruleFieldsUpdated = count(array_intersect(array_keys($data), [
            'rate_type',
            'rate',
            'rounding',
            'applies_to',
            'proportional_basis',
        ])) > 0 || $hasRanges;

        DB::transaction(function () use (
            $interestConfig,
            $data,
            $appliesRateType,
            $hasRanges,
            $rangesData,
            $hasMemberIds,
            $memberIds,
            $ruleFieldsUpdated,
            $actor
        ): void {
            if ($interestConfig->status === InterestConfigStatus::REJECTED) {
                $data['status'] = InterestConfigStatus::DRAFT;
                // Keep checker's return note visible while only period dates change; clear once rules are revised
                if ($ruleFieldsUpdated) {
                    $data['note'] = null;
                }
            }

            $interestConfig->update($data);

            if ($appliesRateType === 'range' && $hasRanges) {
                $this->replaceRanges($interestConfig, $rangesData);
            } elseif ($appliesRateType === 'fixed' && array_key_exists('rate_type', $data)) {
                $interestConfig->ranges()->delete();
            }

            $appliesTo = $data['applies_to'] ?? $interestConfig->applies_to;

            if ($appliesTo === 'selected') {
                if ($hasMemberIds) {
                    $interestConfig->selectedMembers()->sync($memberIds);
                }
            } else {
                $interestConfig->selectedMembers()->detach();
            }

            $interestConfig->entries()->delete();
            $interestConfig->update(['calculation_run_at' => null]);

            $this->auditLogger->log($actor, 'interest.config.updated', $interestConfig, $data);
        });

        return $interestConfig->fresh(self::CONFIG_RELATIONS);
    }

    /**
     * Deletes an interest configuration along with its payouts, entries, ranges, and member links.
     *
     * A configuration that has already paid members can be deleted too, but only by a
     * super administrator. The money already credited to wallets is NOT taken back, and
     * the year can be paid again afterwards, so this is meant for test data.
     */
    public function delete(User $actor, InterestConfig $interestConfig): void
    {
        DB::transaction(function () use ($actor, $interestConfig): void {
            // Waits for a disbursement that is in progress
            InterestConfig::query()->lockForUpdate()->findOrFail($interestConfig->getKey());

            $paidPayouts = $interestConfig->payouts()->where('status', InterestPayoutStatus::PAID->value)->count();

            abort_if(
                $paidPayouts > 0 && ! $actor->hasRole(Roles::SUPER_ADMIN),
                Response::HTTP_FORBIDDEN,
                'Only a super administrator can delete a configuration that has already paid members.'
            );

            $payload = [
                'year'         => $interestConfig->year,
                'status'       => $interestConfig->status->value,
                'paid_payouts' => $paidPayouts,
            ];

            $this->auditLogger->log($actor, 'interest.config.deleted', $interestConfig, $payload);

            $interestConfig->payouts()->delete();
            $interestConfig->entries()->delete();
            $interestConfig->ranges()->delete();
            $interestConfig->selectedMembers()->detach();
            $interestConfig->delete();
        });
    }

    /**
     * @param  array<int, array{from_amount: mixed, to_amount?: mixed, rate: mixed}>  $rangesData
     */
    private function replaceRanges(InterestConfig $config, array $rangesData): void
    {
        $config->ranges()->delete();
        usort($rangesData, fn ($a, $b): int => bccomp((string) $a['from_amount'], (string) $b['from_amount'], 2));

        foreach ($rangesData as $order => $rangeItem) {
            $config->ranges()->create([
                'from_amount' => $rangeItem['from_amount'],
                'to_amount'   => $rangeItem['to_amount'] ?? null,
                'rate'        => $rangeItem['rate'],
                'order'       => $order + 1,
            ]);
        }
    }
}
