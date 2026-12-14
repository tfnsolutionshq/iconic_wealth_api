<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Actions\Admin\Interest\CalculateInterestAction;
use App\Enums\InterestConfigStatus;
use App\Models\InterestConfig;
use App\Models\User;
use App\Services\InterestEligibilityResolver;

/**
 * Whether a member qualifies for a year's interest.
 *
 * Until the figures are approved the answer is provisional: it follows the rules
 * the calculation applies to the member's savings so far, and never exposes
 * calculated figures that can still change.
 */
final class BuildInterestEligibilityAction
{
    public function __construct(
        private readonly CalculateInterestAction $calculator,
        private readonly InterestEligibilityResolver $resolver,
    ) {
    }

    /**
     * @return array{year: int, eligible: bool, status: string, label: string, reason: ?string, is_final: bool}
     */
    public function execute(User $member, int $year): array
    {
        $config = InterestConfig::query()
            ->where('year', $year)
            ->with(['selectedMembers:id', 'ranges'])
            ->first();

        $isFinal = in_array($config?->status, [
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $evaluation = $this->calculator->evaluateMember($member, $year);

        $verdict = $isFinal
            ? $this->resolver->resolve(
                $config,
                $config->entries()->where('member_id', $member->getKey())->first(),
                $member->getKey(),
                $year,
                $evaluation['contributions'],
                $evaluation['forfeiture_reason'],
                $evaluation['interest_contributions'],
            )
            : $this->resolver->provisional(
                $config,
                $member->getKey(),
                $year,
                $evaluation['contributions'],
                $evaluation['forfeiture_reason'],
                $evaluation['interest_contributions'],
            );

        return [
            'year' => $year,
            'eligible' => $verdict['status'] === 'eligible',
            ...$verdict,
            'is_final' => $isFinal,
        ];
    }
}
