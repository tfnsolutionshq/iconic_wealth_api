<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\SavingsCycle as SavingsCycleModel;
use App\Support\SavingsCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SavingsCycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_lock_day_set_on_the_cycle_is_used(): void
    {
        $this->assertSame(5, SavingsCycle::lockDay(2026));

        $cycle = SavingsCycleModel::query()->create([
            'year' => 2026,
            'payout_date' => '2026-12-14',
            'lock_day' => 12,
        ]);

        $this->assertSame('2026-07-12 00:00:00', SavingsCycle::deadline(2026, 6)->toDateTimeString());
        $this->assertSame([2026, 5], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 7, 11, 23)));
        $this->assertSame([2026, 6], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 7, 12)));

        // November's deadline falls in December and belongs to its own cycle year
        $this->assertSame([2026, 10], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 12, 11)));
        $this->assertSame('2027-02-05 00:00:00', SavingsCycle::deadline(2027, 1)->toDateTimeString());

        $cycle->update(['lock_day' => 20]);

        $this->assertSame('2026-07-20 00:00:00', SavingsCycle::deadline(2026, 6)->toDateTimeString());
    }

    public function test_december_is_not_a_saving_month(): void
    {
        $this->assertTrue(SavingsCycle::isSavingMonth(1));
        $this->assertTrue(SavingsCycle::isSavingMonth(11));
        $this->assertFalse(SavingsCycle::isSavingMonth(12));
    }

    public function test_periods_roll_over_the_year_boundary(): void
    {
        $this->assertSame([2026, 2], SavingsCycle::nextPeriod(2026, 1));
        $this->assertSame([2027, 1], SavingsCycle::nextPeriod(2026, 11));
        $this->assertSame([2025, 11], SavingsCycle::previousPeriod(2026, 1));
    }

    public function test_december_resolves_to_the_next_january(): void
    {
        $this->assertSame([2027, 1], SavingsCycle::currentOrNextPeriod(Carbon::create(2026, 12, 20)));
        $this->assertSame([2026, 6], SavingsCycle::currentOrNextPeriod(Carbon::create(2026, 6, 20)));
    }

    public function test_deadline_is_the_fifth_of_the_following_month(): void
    {
        $this->assertSame('2026-07-05 00:00:00', SavingsCycle::deadline(2026, 6)->toDateTimeString());
        $this->assertSame('2026-12-05 00:00:00', SavingsCycle::deadline(2026, 11)->toDateTimeString());
    }

    public function test_a_month_is_not_lockable_before_the_fifth(): void
    {
        $this->assertSame([2026, 5], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 7, 4, 23)));
    }

    public function test_a_month_becomes_lockable_on_the_fifth(): void
    {
        $this->assertSame([2026, 6], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 7, 5, 0)));
        $this->assertSame([2026, 6], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 7, 20, 12)));
    }

    public function test_lockable_period_crosses_the_year_boundary(): void
    {
        $this->assertSame([2026, 10], SavingsCycle::lastLockablePeriod(Carbon::create(2027, 1, 3, 12)));
        $this->assertSame([2026, 11], SavingsCycle::lastLockablePeriod(Carbon::create(2026, 12, 6, 12)));
    }

    public function test_later_period_returns_the_later_of_two(): void
    {
        $this->assertSame([2026, 7], SavingsCycle::laterPeriod([2026, 6], [2026, 7]));
        $this->assertSame([2026, 7], SavingsCycle::laterPeriod([2026, 7], [2026, 6]));
        $this->assertSame([2027, 1], SavingsCycle::laterPeriod([2026, 11], [2027, 1]));
    }
}
