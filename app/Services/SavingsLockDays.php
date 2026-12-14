<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SavingsCycle;
use App\Support\SavingsCycle as SavingsCycleHelper;

/**
 * The admin-configured lock day of each cycle year.
 *
 * Deadlines are calculated many times per request, so the days are loaded once
 * and kept until a cycle changes. Bound as scoped, so every request and queued
 * job starts fresh.
 */
final class SavingsLockDays
{
    /**
     * @var array<int, int>|null lock day keyed by cycle year
     */
    private ?array $days = null;

    public function forYear(int $year): int
    {
        $this->days ??= SavingsCycle::query()
            ->pluck('lock_day', 'year')
            ->map(fn (mixed $day): int => (int) $day)
            ->all();

        return $this->days[$year] ?? SavingsCycleHelper::DEFAULT_LOCK_DAY;
    }

    public function flush(): void
    {
        $this->days = null;
    }
}
