<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Models\InterestConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared validation and rate-tier resolution helpers for interest configurations.
 */
final class InterestRangeHelper
{
    /**
     * Ensures tiered amount ranges are non-empty, monotonic, gapless, and non-overlapping.
     *
     * @param  array<int, array{from_amount: mixed, to_amount?: mixed, rate: mixed}>  $ranges
     */
    public static function validateRanges(array $ranges): void
    {
        if (empty($ranges)) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'At least one range is required when rate type is range.');
        }

        usort($ranges, fn ($a, $b): int => bccomp((string) $a['from_amount'], (string) $b['from_amount'], 2));

        $count = count($ranges);

        for ($i = 0; $i < $count; $i++) {
            $current = $ranges[$i];
            $currentFrom = (string) $current['from_amount'];
            $currentTo = isset($current['to_amount']) && $current['to_amount'] !== null && $current['to_amount'] !== ''
                ? (string) $current['to_amount']
                : null;

            if ($currentTo !== null && bccomp($currentTo, $currentFrom, 2) <= 0) {
                abort(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'Invalid range at Tier #'.($i + 1).": to_amount ({$currentTo}) must be greater than from_amount ({$currentFrom})."
                );
            }

            if ($currentTo === null && $i < $count - 1) {
                abort(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    'Open-ended range (with no to_amount) at Tier #'.($i + 1).' must be the last tier.'
                );
            }

            if ($i < $count - 1) {
                $nextFrom = (string) $ranges[$i + 1]['from_amount'];

                if (bccomp($nextFrom, (string) $currentTo, 2) <= 0) {
                    abort(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        'Range overlap detected: Tier #'.($i + 2)." starts at {$nextFrom} which overlaps with Tier #".($i + 1)." ending at {$currentTo}."
                    );
                }

                $expectedNextInteger = bcadd((string) $currentTo, '1', 2);
                $expectedNextDecimal = bcadd((string) $currentTo, '0.01', 2);

                $matchesInteger = bccomp($nextFrom, $expectedNextInteger, 2) === 0;
                $matchesDecimal = bccomp($nextFrom, $expectedNextDecimal, 2) === 0;

                if (! $matchesInteger && ! $matchesDecimal) {
                    abort(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        'Range gap detected between Tier #'.($i + 1).' and Tier #'.($i + 2).': Tier #'.($i + 2)." starts at {$nextFrom}, but Tier #".($i + 1)." ends at {$currentTo}. Expected Tier #".($i + 2)." to start at {$expectedNextInteger} (or {$expectedNextDecimal})."
                    );
                }
            }
        }
    }

    /**
     * Resolves the annual interest percentage applicable to a member's contributions.
     */
    public static function resolveRateForAmount(string $amount, InterestConfig $config): string
    {
        if ($config->rate_type === 'fixed') {
            return (string) ($config->rate ?? '0.00');
        }

        $ranges = $config->ranges;
        if ($ranges->isEmpty()) {
            return (string) ($config->rate ?? '0.00');
        }

        $tiers = $ranges->sort(fn ($a, $b): int => bccomp((string) $a->from_amount, (string) $b->from_amount, 2))->values();

        foreach ($tiers as $index => $range) {
            if (bccomp($amount, (string) $range->from_amount, 2) < 0) {
                continue;
            }

            $to = $range->to_amount !== null ? (string) $range->to_amount : null;
            $next = $tiers->get($index + 1);

            // Tiers may be written as "to 100,000" then "from 100,001": an amount
            // in between still belongs to the lower tier
            $belongs = $to === null
                || bccomp($amount, $to, 2) <= 0
                || ($next !== null && bccomp($amount, (string) $next->from_amount, 2) < 0);

            if ($belongs) {
                return (string) $range->rate;
            }
        }

        return '0.00';
    }
}
