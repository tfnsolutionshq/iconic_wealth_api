<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Actions\Savings\AutoLockSavingsMonthsAction;
use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\PaystackService;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatchUpSavingsTest extends TestCase
{
    use RefreshDatabase;

    private const SUMMARY = '/api/v1/savings';
    private const TARGET = '/api/v1/savings/target';
    private const CONTRIBUTIONS = '/api/v1/savings/contributions';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);

        SavingsCycle::query()->firstOrCreate(
            ['year' => 2026],
            [
                'minimum_per_payment'         => '10000.00',
                'platform_charge_per_payment' => '100.00',
                'mid_year_cutoff_month'       => 'September',
                'payout_date'                 => '2026-12-14',
            ]
        );

        $this->fakePaystack();
    }

    private function fakePaystack(): void
    {
        Http::preventStrayRequests();

        Http::fake([
            'api.paystack.co/transaction/initialize' => function (HttpRequest $request) {
                $payload = $request->data();
                $reference = (string) ($payload['reference'] ?? 'reference');

                return Http::response([
                    'status' => true,
                    'message' => 'Authorization URL created',
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/'.$reference,
                        'access_code' => 'ac_'.$reference,
                        'reference' => $reference,
                    ],
                ], 200);
            },
            'api.paystack.co/transaction/verify/*' => function (HttpRequest $request) {
                $reference = rawurldecode(Str::afterLast($request->url(), '/'));
                $contribution = SavingsContribution::query()->where('reference', $reference)->first();

                return Http::response([
                    'status' => true,
                    'message' => 'Verification successful',
                    'data' => [
                        'reference' => $reference,
                        'status' => 'success',
                        'currency' => 'NGN',
                        'amount' => $contribution === null
                            ? 0
                            : PaystackService::toSubunit((string) $contribution->amount),
                    ],
                ], 200);
            },
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function setNow(string $dateTime): void
    {
        Carbon::setTestNow(Carbon::parse($dateTime));
    }

    private function member(string $approvedAt): User
    {
        $cycle = SavingsCycle::forYear(2026);

        $member = User::factory()->member()->create([
            'approved_at'      => $approvedAt,
            'savings_cycle_id' => $cycle?->id,
        ]);

        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    private function authed(User $member): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member));
    }

    public function test_mid_year_joiner_starts_saving_from_january_without_setting_target(): void
    {
        $this->setNow('2026-06-15 10:00:00');
        $member = $this->member('2026-06-10 09:00:00');

        // Member contributes directly without calling POST /target
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10100])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.savings_month.period', '2026-01');

        $this->assertDatabaseHas('savings_months', [
            'member_id' => $member->id,
            'year' => 2026,
            'month' => 1,
            'period' => '2026-01',
            'target_amount' => null,
            'status' => 'open',
        ]);
    }

    public function test_catch_up_rejects_payments_below_global_minimum(): void
    {
        $this->setNow('2026-06-15 10:00:00');
        $member = $this->member('2026-06-10 09:00:00');

        // 5,000 gross = 4,900 net (< 10,000 global minimum)
        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_contribution_amount');
    }

    private function pay(User $member, int $amount): SavingsContribution
    {
        $reference = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => $amount])
            ->assertStatus(201)
            ->json('data.contribution.reference');

        $contribution = SavingsContribution::where('reference', $reference)->firstOrFail();

        return app(ConfirmSavingsContributionAction::class)->confirm($contribution, 'ps-'.$reference);
    }

    /**
     * @return array<int, array{0: string, 1: string}> month => [saved, status]
     */
    private function ledger(User $member): array
    {
        return $member->savingsMonths()->orderBy('month')->get()
            ->mapWithKeys(fn (SavingsMonth $month): array => [
                $month->month => [$month->savedAmount(), $month->status->value],
            ])
            ->all();
    }

    public function test_catch_up_payments_split_across_months_up_to_the_current_month(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-03-10 09:00:00');

        $first = $this->pay($member, 12000);

        $this->assertSame([
            1 => ['10000.00', 'locked'],
            2 => ['2000.00', 'open'],
        ], $this->ledger($member));

        // The charge is added once, on top, and the split adds up to what was paid
        $this->assertSame('100.00', $first->platform_charge);
        $this->assertSame('10100.00', $first->amount);
        $this->assertEquals(12100, $member->savingsContributions()->sum('amount'));
        $this->assertEquals(100, $member->savingsContributions()->sum('platform_charge'));

        $this->pay($member, 15000);

        $this->assertSame([
            1 => ['10000.00', 'locked'],
            2 => ['10000.00', 'locked'],
            3 => ['7000.00', 'open'],
        ], $this->ledger($member));
    }

    public function test_large_catch_up_payment_leaves_the_rest_in_the_current_month(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-03-10 09:00:00');

        $this->pay($member, 100000);

        $this->assertSame([
            1 => ['10000.00', 'locked'],
            2 => ['10000.00', 'locked'],
            3 => ['80000.00', 'open'],
        ], $this->ledger($member));
    }

    public function test_checkout_adds_the_platform_charge_and_verification_returns_the_allocations(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-03-10 09:00:00');

        $reference = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 12000])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.amount', '12100.00')
            ->assertJsonPath('data.contribution.net_amount', '12000.00')
            ->assertJsonPath('data.total_paid', '12100.00')
            ->assertJsonPath('data.total_net', '12000.00')
            ->assertJsonPath('data.total_charge', '100.00')
            ->json('data.contribution.reference');

        Http::assertSent(fn (HttpRequest $request): bool => ($request->data()['amount'] ?? null) === 1210000);

        app(ConfirmSavingsContributionAction::class)->confirm(
            SavingsContribution::where('reference', $reference)->firstOrFail(),
            'ps-ref'
        );

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$reference.'/verify')
            ->assertOk()
            ->assertJsonCount(2, 'data.allocations')
            ->assertJsonPath('data.allocations.0.net_amount', '10000.00')
            ->assertJsonPath('data.allocations.1.net_amount', '2000.00')
            ->assertJsonPath('data.allocations.1.savings_month.period', '2026-02')
            ->assertJsonPath('data.total_paid', '12100.00')
            ->assertJsonPath('data.total_net', '12000.00')
            ->assertJsonPath('data.total_charge', '100.00');
    }

    public function test_totals_cover_every_month_of_a_four_month_catch_up_payment(): void
    {
        $this->setNow('2026-04-15 10:00:00');
        $member = $this->member('2026-04-10 09:00:00');
        $reference = $this->pay($member, 40000)->reference;

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$reference.'/verify')
            ->assertOk()
            ->assertJsonCount(4, 'data.allocations')
            ->assertJsonPath('data.contribution.net_amount', '10000.00')
            ->assertJsonPath('data.total_paid', '40100.00')
            ->assertJsonPath('data.total_net', '40000.00')
            ->assertJsonPath('data.total_charge', '100.00')
            ->assertJsonPath('data.allocations.3.savings_month.period', '2026-04');
    }

    public function test_skipped_month_after_getting_in_sync_is_forfeited_without_catch_up(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-03-10 09:00:00');
        $this->pay($member, 30000);

        // April is skipped entirely
        $this->setNow('2026-05-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $this->assertSame([
            1 => ['10000.00', 'locked'],
            2 => ['10000.00', 'locked'],
            3 => ['10000.00', 'locked'],
            4 => ['0.00', 'defaulted'],
        ], $this->ledger($member));

        // The next payment goes to May, and may be below the catch-up minimum
        $may = $this->pay($member, 3000);

        $this->assertSame('2026-05', $may->savingsMonth?->period);
        $this->assertSame(['0.00', 'defaulted'], $this->ledger($member)[4]);
    }

    public function test_skipped_month_is_not_paid_into_even_before_the_closing_job_runs(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-03-10 09:00:00');
        $this->pay($member, 30000);

        $this->setNow('2026-06-10 10:00:00');

        $this->assertSame('2026-06', $this->pay($member, 5000)->savingsMonth?->period);
    }

    public function test_current_month_below_the_minimum_is_forfeited_on_the_fifth(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-03-10 09:00:00');
        $this->pay($member, 27000);

        $this->setNow('2026-04-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $this->assertSame(['7000.00', 'defaulted'], $this->ledger($member)[3]);
    }

    public function test_member_who_never_reached_the_current_month_keeps_catching_up(): void
    {
        $this->setNow('2026-03-15 10:00:00');
        $member = $this->member('2026-01-05 09:00:00');
        $this->pay($member, 20000);

        $this->setNow('2026-04-10 10:00:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $this->assertSame('2026-03', $this->pay($member, 10000)->savingsMonth?->period);
        $this->assertSame(['10000.00', 'locked'], $this->ledger($member)[3]);
    }

    public function test_catch_up_month_cannot_be_manually_locked(): void
    {
        $this->setNow('2026-06-15 10:00:00');
        $member = $this->member('2026-06-10 09:00:00');

        $january = $member->savingsMonths()->create([
            'year' => 2026,
            'month' => 1,
            'period' => '2026-01',
            'target_amount' => null,
            'status' => SavingsMonthStatus::OPEN,
        ]);

        $this->authed($member)
            ->postJson('/api/v1/savings/months/'.$january->id.'/lock')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_month_not_lockable');
    }

    public function test_catch_up_closes_with_november_on_december_5(): void
    {
        $this->setNow('2026-11-16 10:00:00');
        $member = $this->member('2026-11-02 09:00:00');
        $this->pay($member, 10000);

        $this->setNow('2026-12-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $ledger = $this->ledger($member);
        $this->assertCount(11, $ledger);
        $this->assertSame(['10000.00', 'locked'], $ledger[1]);
        $this->assertSame(['0.00', 'defaulted'], $ledger[2]);
        $this->assertSame(['0.00', 'defaulted'], $ledger[11]);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_cycle_not_started');
    }

    public function test_catch_up_member_with_unmet_month_is_protected_from_fifth_of_month_auto_default(): void
    {
        $member = $this->member('2026-06-10 09:00:00');

        $this->setNow('2026-06-10 09:00:00');
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk();

        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();

        // 5 July 2026 — January has 0 saved, must NOT be defaulted because member joined in June
        $this->setNow('2026-07-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $january->refresh();
        $this->assertSame(SavingsMonthStatus::OPEN, $january->status);
    }

    public function test_caught_up_member_follows_normal_rules_and_fifth_lock_for_subsequent_months(): void
    {
        $member = $this->member('2026-06-10 09:00:00');
        $this->setNow('2026-06-10 09:00:00');

        // Catch up Jan through May (5 one-time payments, each auto-locks immediately)
        for ($m = 1; $m <= 5; $m++) {
            $resp = $this->authed($member)
                ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
                ->assertStatus(201)
                ->assertJsonPath('data.contribution.savings_month.period', sprintf('2026-%02d', $m));

            $c = SavingsContribution::where('reference', $resp->json('data.contribution.reference'))->firstOrFail();
            app(ConfirmSavingsContributionAction::class)->confirm($c, 'ref-'.$m);
        }

        // Now in June (joining month, normal rules): paying 10,100 does NOT auto-lock immediately!
        $juneResp = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.savings_month.period', '2026-06');

        $juneContribution = SavingsContribution::where('reference', $juneResp->json('data.contribution.reference'))->firstOrFail();
        app(ConfirmSavingsContributionAction::class)->confirm($juneContribution, 'ref-6');

        $june = SavingsMonth::where('member_id', $member->id)->where('period', '2026-06')->firstOrFail();
        $this->assertSame(SavingsMonthStatus::OPEN, $june->status);

        // Lock June manually so July opens
        $this->authed($member)
            ->postJson('/api/v1/savings/months/'.$june->id.'/lock')
            ->assertOk();

        // Open July with partial payment (5,000 gross = 4,900 net < 10,000)
        $this->setNow('2026-07-10 09:00:00');
        $julyResp = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.savings_month.period', '2026-07');

        app(ConfirmSavingsContributionAction::class)->confirm(
            SavingsContribution::where('reference', $julyResp->json('data.contribution.reference'))->firstOrFail(),
            'ref-7'
        );

        // On 5 August 2026, July has < 10k so it is DEFAULTED by normal 5th lockup
        $this->setNow('2026-08-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $july = SavingsMonth::where('member_id', $member->id)->where('period', '2026-07')->firstOrFail();
        $this->assertSame(SavingsMonthStatus::DEFAULTED, $july->status);
    }

    public function test_january_payment_in_january_is_not_catch_up(): void
    {
        $member = $this->member('2026-01-05 09:00:00');

        $this->setNow('2026-01-05 09:00:00');
        $this->pay($member, 5000);

        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();
        $this->assertSame(SavingsMonthStatus::OPEN, $january->status);

        // 5 February 2026 — January has < 10k confirmed so normal member is defaulted
        $this->setNow('2026-02-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $january->refresh();
        $this->assertSame(SavingsMonthStatus::DEFAULTED, $january->status);
    }

    public function test_api_exposes_is_catch_up_flag_on_summary_and_months(): void
    {
        $this->setNow('2026-06-15 10:00:00');
        $member = $this->member('2026-06-10 09:00:00');

        // Before first payment: summary & next_period report is_catch_up = true
        $this->authed($member)
            ->getJson(self::SUMMARY)
            ->assertOk()
            ->assertJsonPath('data.is_catch_up', true)
            ->assertJsonPath('data.next_period.period', '2026-01')
            ->assertJsonPath('data.next_period.is_catch_up', true);

        // Calendar months: Jan-May are catch-up, Jun-Nov are not
        $months = $this->authed($member)
            ->getJson('/api/v1/savings/months?year=2026')
            ->assertOk()
            ->json('data');

        $this->assertTrue($months[0]['is_catch_up']);  // Jan
        $this->assertTrue($months[4]['is_catch_up']);  // May
        $this->assertFalse($months[5]['is_catch_up']); // Jun

        // Pay Jan-May (catch-up)
        for ($m = 1; $m <= 5; $m++) {
            $resp = $this->authed($member)
                ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
                ->assertStatus(201);

            $c = SavingsContribution::where('reference', $resp->json('data.contribution.reference'))->firstOrFail();
            app(ConfirmSavingsContributionAction::class)->confirm($c, 'ref-flag-'.$m);
        }

        // Now caught up to June: summary reports is_catch_up = false
        $this->authed($member)
            ->getJson(self::SUMMARY)
            ->assertOk()
            ->assertJsonPath('data.is_catch_up', false)
            ->assertJsonPath('data.next_period.period', '2026-06')
            ->assertJsonPath('data.next_period.is_catch_up', false);
    }

    private function createPayoutBatch(User $member, int $year): void
    {
        $config = InterestConfig::create([
            'year' => $year,
            'savings_start' => $year.'-01-01',
            'savings_end' => $year.'-11-30',
            'contribution_close' => $year.'-12-05',
            'rate' => 10.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
            'status' => InterestConfigStatus::APPROVED,
            'created_by_id' => $member->id,
        ]);

        $entry = InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member->id,
            'total_contributions' => '10000.00',
            'share_percent' => '100.0000',
            'applied_rate' => '10.00',
            'interest_amount' => '0.00',
            'status' => InterestEntryStatus::ELIGIBLE,
        ]);

        InterestPayout::create([
            'interest_config_id' => $config->id,
            'interest_entry_id' => $entry->id,
            'member_id' => $member->id,
            'savings_amount' => '10000.00',
            'interest_amount' => '0.00',
            'total_payout' => '10000.00',
            'status' => InterestPayoutStatus::PENDING,
        ]);
    }

    public function test_no_contribution_or_target_is_accepted_once_the_year_has_a_payout_batch(): void
    {
        // Well before catch-up would normally close on 5 December
        $this->setNow('2026-09-15 10:00:00');
        $member = $this->member('2026-09-10 09:00:00');
        $this->pay($member, 10000);

        $this->createPayoutBatch($member, 2026);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_cycle_not_started');

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 20000])
            ->assertStatus(422);

        $this->assertSame(1, $member->savingsContributions()->count());
    }

    public function test_a_payout_batch_for_another_year_does_not_block_contributions(): void
    {
        $this->setNow('2026-09-15 10:00:00');
        $member = $this->member('2026-09-10 09:00:00');

        $this->createPayoutBatch($member, 2025);

        $this->pay($member, 10000);

        $this->assertSame(1, $member->savingsContributions()->count());
    }
}
