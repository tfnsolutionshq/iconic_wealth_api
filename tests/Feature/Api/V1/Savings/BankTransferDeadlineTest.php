<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Models\BankTransferPayment;
use App\Models\SavingsMonth;
use App\Support\Roles;
use App\Support\SavingsCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BankTransferTestHelpers;
use Tests\TestCase;

/**
 * A member who tells us they paid before a deadline is not penalised for how
 * long an admin takes to approve, and catch-up payments split as they do today.
 */
class BankTransferDeadlineTest extends TestCase
{
    use BankTransferTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBankTransfers();

        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->tearDownBankTransfers();

        parent::tearDown();
    }

    private function januaryDeadline(): Carbon
    {
        return Carbon::instance(SavingsCycle::deadline(2026, 1));
    }

    private function januaryMonth(\App\Models\User $member): SavingsMonth
    {
        return SavingsMonth::query()->where('member_id', $member->id)->where('year', 2026)->where('month', 1)->firstOrFail();
    }

    public function test_without_a_transfer_a_short_month_is_defaulted_at_the_deadline(): void
    {
        // The control for the tests below: the same member, but no transfer waiting
        $member = $this->memberWithJanuarySavings('5000');

        $this->travelTo($this->januaryDeadline()->addDays(3));
        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertSame('defaulted', $this->januaryMonth($member)->status->value);
    }

    public function test_a_transfer_marked_paid_before_the_deadline_keeps_the_month_open_until_reviewed(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $member = $this->memberWithJanuarySavings('5000');

        $this->travelTo($this->januaryDeadline()->subDays(2)->setTime(10, 0));
        $transfer = $this->startTransfer($member, '5000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();
        $paidAt = BankTransferPayment::query()->findOrFail($transfer['id'])->marked_paid_at;

        // The deadline passes while the admin has not looked yet
        $this->travelTo($this->januaryDeadline()->addDays(3));
        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertSame('open', $this->januaryMonth($member)->status->value);

        // Approved days late: counted in the month the member paid for, dated when they paid
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')->assertOk();

        $january = $this->januaryMonth($member);
        $this->assertSame('10000.00', $january->savedAmount());
        $this->assertTrue(BankTransferPayment::query()->findOrFail($transfer['id'])->contribution->confirmed_at->equalTo($paidAt));

        // With the money counted the month closes normally
        $this->travelTo($this->januaryDeadline()->addDays(4));
        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertSame('locked', $this->januaryMonth($member)->status->value);
    }

    public function test_a_transfer_marked_paid_after_the_deadline_gets_no_protection(): void
    {
        $member = $this->memberWithJanuarySavings('5000');

        $this->travelTo($this->januaryDeadline()->subDays(2)->setTime(10, 0));
        $transfer = $this->startTransfer($member, '5000');

        $this->travelTo($this->januaryDeadline()->addDays(3));
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();
        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertSame('defaulted', $this->januaryMonth($member)->status->value);

        // Approving it later does not reopen a month the member missed
        $this->authed($this->staffUser(Roles::ADMIN))->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')->assertOk();

        $this->assertSame('defaulted', $this->januaryMonth($member)->status->value);
    }

    public function test_a_rejected_transfer_no_longer_protects_the_month(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $member = $this->memberWithJanuarySavings('5000');

        $this->travelTo($this->januaryDeadline()->subDays(2)->setTime(10, 0));
        $transfer = $this->startTransfer($member, '5000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();

        $this->travelTo($this->januaryDeadline()->addDays(3));
        $this->artisan('savings:close-months')->assertSuccessful();
        $this->assertSame('open', $this->januaryMonth($member)->status->value);

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/reject', ['reason' => 'Not received'])->assertOk();

        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertSame('defaulted', $this->januaryMonth($member)->status->value);
    }

    public function test_an_on_time_transfer_reinstates_a_month_that_was_defaulted_meanwhile(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $member = $this->memberWithJanuarySavings('5000');

        $this->travelTo($this->januaryDeadline()->subDays(2)->setTime(10, 0));
        $transfer = $this->startTransfer($member, '5000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();

        // Something closed the month as defaulted before the admin got to it
        $this->januaryMonth($member)->forceFill([
            'status' => 'defaulted',
            'lock_type' => 'auto',
            'locked_at' => $this->januaryDeadline(),
        ])->save();

        $this->travelTo($this->januaryDeadline()->addDays(3));
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')->assertOk();

        $this->assertSame('locked', $this->januaryMonth($member)->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.month.reinstated', 'actor_id' => $admin->id]);
    }

    public function test_a_catch_up_transfer_splits_as_it_would_have_when_the_member_paid(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);

        // 10 March, never paid before: January and February are still to catch up
        $this->travelTo('2026-03-10 09:00:00');
        $member = $this->memberUser();
        $transfer = $this->startTransfer($member, '25000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();

        // The admin approves after catch-up has closed with November
        $this->travelTo(Carbon::instance(SavingsCycle::deadline(2026, 11))->addDays(3));
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')->assertOk();

        $months = $member->savingsMonths()->orderBy('month')->get()->keyBy('month');

        $this->assertSame('locked', $months[1]->status->value);
        $this->assertSame('10000.00', $months[1]->savedAmount());
        $this->assertSame('locked', $months[2]->status->value);
        $this->assertSame('10000.00', $months[2]->savedAmount());
        $this->assertSame('open', $months[3]->status->value);
        $this->assertSame('5000.00', $months[3]->savedAmount());
        $this->assertCount(3, $months);

        // Dated when the member paid, not when it was approved
        $this->assertSame(
            ['2026-03-10'],
            $member->savingsContributions()->where('status', 'confirmed')->get()
                ->map(fn ($contribution) => $contribution->confirmed_at->toDateString())->unique()->values()->all(),
        );
    }

    public function test_a_catch_up_transfer_below_the_minimum_is_refused(): void
    {
        $this->travelTo('2026-03-10 09:00:00');

        $this->authed($this->memberUser())
            ->postJson(self::TRANSFERS, ['amount' => '9999'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_contribution_amount');
    }
}
