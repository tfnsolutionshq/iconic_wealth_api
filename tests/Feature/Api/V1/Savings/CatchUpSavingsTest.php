<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Actions\Savings\AutoLockSavingsMonthsAction;
use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Enums\SavingsMonthStatus;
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

    public function test_catch_up_payment_of_15000_saves_full_amount_to_january_locks_it_and_moves_to_february(): void
    {
        $this->setNow('2026-06-15 10:00:00');
        $member = $this->member('2026-06-10 09:00:00');

        // Pay 15,100 gross = 15,000 net (with 100 platform charge)
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 15100])
            ->assertStatus(201);

        $ref = $response->json('data.contribution.reference');
        $contribution = SavingsContribution::where('reference', $ref)->firstOrFail();

        app(ConfirmSavingsContributionAction::class)->confirm($contribution, 'paystack-test-ref');

        // Full 15,000.00 saved into January and January is immediately locked
        $january = SavingsMonth::where('member_id', $member->id)->where('period', '2026-01')->firstOrFail();
        $this->assertSame('15000.00', $january->savedAmount());
        $this->assertSame(SavingsMonthStatus::LOCKED, $january->status);

        // Next period in summary is now February
        $this->authed($member)
            ->getJson(self::SUMMARY)
            ->assertOk()
            ->assertJsonPath('data.active_month', null)
            ->assertJsonPath('data.next_period.period', '2026-02')
            ->assertJsonPath('data.summary.total_saved', '15000.00');

        // Next payment automatically targets February
        $nextResponse = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10100])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.savings_month.period', '2026-02');

        $febRef = $nextResponse->json('data.contribution.reference');
        app(ConfirmSavingsContributionAction::class)->confirm(
            SavingsContribution::where('reference', $febRef)->firstOrFail(),
            'paystack-feb-ref'
        );

        $february = SavingsMonth::where('member_id', $member->id)->where('period', '2026-02')->firstOrFail();
        $this->assertSame('10000.00', $february->savedAmount());
        $this->assertSame(SavingsMonthStatus::LOCKED, $february->status);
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

    public function test_november_catch_up_unlocked_january_locks_on_december_5_and_next_payment_is_february(): void
    {
        // Member joined in November 2026
        $member = $this->member('2026-11-02 09:00:00');

        // Suppose January catch-up has >= 10k confirmed but remained OPEN in November
        $january = $member->savingsMonths()->create([
            'year' => 2026,
            'month' => 1,
            'period' => '2026-01',
            'target_amount' => null,
            'status' => SavingsMonthStatus::OPEN,
        ]);

        SavingsContribution::create([
            'member_id' => $member->id,
            'savings_month_id' => $january->id,
            'reference' => 'IWH-SAV-NOV-CATCHUP',
            'amount' => '10100.00',
            'platform_charge' => '100.00',
            'net_amount' => '10000.00',
            'channel' => 'paystack',
            'status' => 'confirmed',
            'confirmed_at' => Carbon::parse('2026-11-16 10:00:00'),
        ]);

        // On 5th of December 2026, auto-lock runs
        $this->setNow('2026-12-05 00:30:00');
        app(AutoLockSavingsMonthsAction::class)->execute();

        $january->refresh();
        $this->assertSame(SavingsMonthStatus::LOCKED, $january->status);

        // Next payment goes to February 2026
        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10100])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.savings_month.period', '2026-02');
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
                ->postJson(self::CONTRIBUTIONS, ['amount' => 10100])
                ->assertStatus(201)
                ->assertJsonPath('data.contribution.savings_month.period', sprintf('2026-%02d', $m));

            $c = SavingsContribution::where('reference', $resp->json('data.contribution.reference'))->firstOrFail();
            app(ConfirmSavingsContributionAction::class)->confirm($c, 'ref-'.$m);
        }

        // Now in June (joining month, normal rules): paying 10,100 does NOT auto-lock immediately!
        $juneResp = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10100])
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

    public function test_normal_member_who_joined_in_january_does_not_use_catch_up(): void
    {
        $member = $this->member('2026-01-05 09:00:00');

        $this->setNow('2026-01-05 09:00:00');
        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201);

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
                ->postJson(self::CONTRIBUTIONS, ['amount' => 10100])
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
}
