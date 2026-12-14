<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Actions\Admin\Interest\InterestFormula;
use App\Enums\NotificationEvent;
use App\Enums\SavingsRule;
use App\Models\InterestConfig;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Support\SavingsCycle as SavingsCycleHelper;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class UpsertSavingsCycleAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(User $actor, array $data): SavingsCycle
    {
        return DB::transaction(function () use ($actor, $data): SavingsCycle {
            $year = (int) $data['year'];

            /** @var SavingsCycle|null $existing */
            $existing = SavingsCycle::forYear($year);

            $previousPayoutDate = $existing?->payout_date?->toDateString();

            $normalized = [
                'year'                        => $year,
                'minimum_per_payment'         => bcadd((string) $data['minimum_per_payment'], '0', 2),
                'platform_charge_per_payment' => bcadd((string) $data['platform_charge_per_payment'], '0', 2),
                'mid_year_cutoff_month'       => $this->normalizeMonth((string) $data['mid_year_cutoff_month']),
                'payout_date'                 => Carbon::parse((string) $data['payout_date'])->toDateString(),
                // Omitting it keeps the saved day, so it is never reset by accident
                'lock_day'                    => (int) ($data['lock_day'] ?? $existing?->lock_day ?? SavingsCycleHelper::DEFAULT_LOCK_DAY),
            ];

            // Null is a real value for these (no limit, default day count), so only a missing key keeps the saved one
            foreach (['interest_default_limit', 'interest_days_per_month', 'interest_days_per_year', 'interest_last_month'] as $field) {
                $normalized[$field] = array_key_exists($field, $data)
                    ? ($data[$field] === null ? null : (int) $data[$field])
                    : $existing?->{$field};
            }

            if ($this->interestRules($normalized) !== $this->interestRules($existing?->getAttributes() ?? [])) {
                $this->discardCalculation($year);
            }

            if ($existing === null) {
                $cycle = SavingsCycle::query()->create(array_merge($normalized, [
                    'created_by_id' => $actor->getKey(),
                    'updated_by_id' => $actor->getKey(),
                ]));

                $this->auditLogger->log($actor, 'savings-cycle.created', $cycle, [
                    'year' => $year,
                    'lock_day' => $cycle->lock_day,
                    'interest_default_limit' => $cycle->interest_default_limit,
                    'interest_days_per_month' => $cycle->interest_days_per_month,
                    'interest_days_per_year' => $cycle->interest_days_per_year,
                    'interest_last_month' => $cycle->interest_last_month,
                ]);

                $this->assignPendingMembers($cycle);
            } else {
                $existing->forceFill(array_merge($normalized, [
                    'updated_by_id' => $actor->getKey(),
                ]))->save();

                $cycle = $existing;

                $this->auditLogger->log($actor, 'savings-cycle.updated', $cycle, [
                    'year' => $year,
                    'lock_day' => $cycle->lock_day,
                    'interest_default_limit' => $cycle->interest_default_limit,
                    'interest_days_per_month' => $cycle->interest_days_per_month,
                    'interest_days_per_year' => $cycle->interest_days_per_year,
                    'interest_last_month' => $cycle->interest_last_month,
                ]);
            }

            $newPayoutDate = $cycle->payout_date->toDateString();

            if ($newPayoutDate !== $previousPayoutDate) {
                $this->notifyPayoutDate($cycle);
            }

            return $cycle->load(['createdBy', 'updatedBy']);
        });
    }

    /**
     * The settings that change a year's interest figures, with defaults applied
     * so that saving a default explicitly does not count as a change.
     *
     * @param  array<string, mixed>  $cycle
     * @return array{0: ?int, 1: int, 2: int, 3: int}
     */
    private function interestRules(array $cycle): array
    {
        $limit = $cycle['interest_default_limit'] ?? null;

        return [
            $limit === null ? null : (int) $limit,
            (int) ($cycle['interest_days_per_month'] ?? InterestFormula::DEFAULT_DAYS_PER_MONTH),
            (int) ($cycle['interest_days_per_year'] ?? InterestFormula::DEFAULT_DAYS_PER_YEAR),
            (int) ($cycle['interest_last_month'] ?? InterestFormula::DEFAULT_LAST_MONTH),
        ];
    }

    /**
     * New interest rules change the figures, so the year's unsubmitted
     * calculation is dropped. Figures already sent for approval cannot change.
     */
    private function discardCalculation(int $year): void
    {
        $config = InterestConfig::query()->where('year', $year)->lockForUpdate()->first();

        if ($config === null) {
            return;
        }

        abort_unless(
            $config->isEditable(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "Interest rules cannot change once {$year} interest has been submitted or approved."
        );

        $config->entries()->delete();
        $config->update(['calculation_run_at' => null]);
    }

    /**
     * When a new cycle is created, auto-assign active members who have no cycle yet.
     */
    private function assignPendingMembers(SavingsCycle $cycle): void
    {
        User::query()
            ->members()
            ->active()
            ->whereNull('savings_cycle_id')
            ->update(['savings_cycle_id' => $cycle->getKey()]);
    }

    /**
     * Notify all members assigned to this cycle about the (new) payout date.
     */
    private function notifyPayoutDate(SavingsCycle $cycle): void
    {
        $formatted = $cycle->payout_date->format('D j M Y');

        $cycle->members()
            ->where('user_type', 'member')
            ->where('status', 'active')
            ->select(['id', 'first_name', 'email'])
            ->chunkById(200, function ($members) use ($cycle, $formatted): void {
                foreach ($members as $member) {
                    $this->notifier->notify(
                        recipient: $member,
                        event: NotificationEvent::PAYOUT_READY->value,
                        category: 'savings',
                        title: 'Payout date confirmed',
                        message: "Your {$cycle->year} savings payout is scheduled on or before {$formatted}.",
                        data: [
                            'savings_cycle_id' => $cycle->getKey(),
                            'year'             => $cycle->year,
                            'payout_date'      => $cycle->payout_date->toDateString(),
                        ],
                        settingEvent: NotificationEvent::PAYOUT_READY,
                    );
                }
            });
    }

    private function normalizeMonth(string $value): string
    {
        $normalized = ucfirst(strtolower(trim($value)));

        return in_array($normalized, SavingsRule::MONTHS, true) ? $normalized : $value;
    }
}
