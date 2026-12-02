<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Enums\SavingsContributionStatus;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SavingsAccountTest extends TestCase
{
    use RefreshDatabase;

    private const SUMMARY = '/api/v1/savings';

    private const MONTHS = '/api/v1/savings/months';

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

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function setNow(string $dateTime): void
    {
        Carbon::setTestNow(Carbon::parse($dateTime));
    }

    private function member(?string $approvedAt = null, ?int $cycleYear = 2026): User
    {
        $cycle = $cycleYear !== null ? SavingsCycle::forYear($cycleYear) : null;

        $attributes = array_filter([
            'approved_at'      => $approvedAt,
            'savings_cycle_id' => $cycle?->id,
        ], fn ($v) => $v !== null);

        $member = User::factory()->member()->create($attributes);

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

    private function memberWithTarget(string $target, string $at = '2026-01-10 09:00:00'): User
    {
        $this->setNow($at);

        $member = $this->member();

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => $target])
            ->assertOk();

        return $member;
    }

    private function openMonth(User $member, int $year, int $month, ?string $target): SavingsMonth
    {
        return $member->savingsMonths()->create([
            'year' => $year,
            'month' => $month,
            'target_amount' => $target,
            'status' => $target === null
                ? SavingsMonthStatus::AWAITING_TARGET
                : SavingsMonthStatus::OPEN,
            'target_set_at' => $target === null ? null : now(),
        ]);
    }

    private function credit(User $member, SavingsMonth $month, string $net): SavingsContribution
    {
        return SavingsContribution::query()->create([
            'member_id' => $member->getKey(),
            'savings_month_id' => $month->getKey(),
            'reference' => 'IWH-SAV-'.strtoupper(Str::random(8)),
            'amount' => $net,
            'platform_charge' => '0.00',
            'net_amount' => $net,
            'channel' => 'manual',
            'status' => SavingsContributionStatus::CONFIRMED,
            'confirmed_at' => now(),
        ]);
    }

    /**
     * Stub the Paystack API. Initialization echoes the reference back and
     * verification resolves the amount from the recorded contribution so the
     * amount check passes.
     */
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

    private function contribute(User $member, string $amount, ?string $channel = null): SavingsContribution
    {
        $payload = ['amount' => $amount];

        if ($channel !== null) {
            $payload['channel'] = $channel;
        }

        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, $payload)
            ->assertStatus(201);

        return SavingsContribution::query()
            ->where('reference', $response->json('data.contribution.reference'))
            ->firstOrFail();
    }

    private function confirm(User $member, SavingsContribution $contribution): void
    {
        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk()
            ->assertJsonPath('data.contribution.status', 'confirmed');
    }

    // ---------------------------------------------------------------------
    // Access control
    // ---------------------------------------------------------------------

    public function test_savings_endpoints_require_authentication(): void
    {
        $this->getJson(self::SUMMARY)->assertStatus(401);
        $this->getJson(self::MONTHS)->assertStatus(401);
        $this->getJson(self::CONTRIBUTIONS)->assertStatus(401);
        $this->postJson(self::TARGET, ['target_amount' => 20000])->assertStatus(401);
        $this->postJson(self::CONTRIBUTIONS, ['amount' => 20000])->assertStatus(401);
        $this->postJson(self::CONTRIBUTIONS.'/IWH-SAV-20260610-ABCD/verify')->assertStatus(401);
    }

    public function test_account_without_savings_permission_is_forbidden(): void
    {
        $member = User::factory()->member()->create();

        $this->authed($member)->getJson(self::SUMMARY)->assertStatus(403);
        $this->authed($member)->postJson(self::TARGET, ['target_amount' => 20000])->assertStatus(403);
        $this->authed($member)->postJson(self::CONTRIBUTIONS, ['amount' => 20000])->assertStatus(403);
    }

    // ---------------------------------------------------------------------
    // Target
    // ---------------------------------------------------------------------

    public function test_member_can_set_a_monthly_target(): void
    {
        $this->setNow('2026-01-10 09:00:00');
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 20000])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.period', '2026-01')
            ->assertJsonPath('data.month_name', 'January')
            ->assertJsonPath('data.target_amount', '20000.00')
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.target_met', false);

        $month = $member->savingsMonths()->firstOrFail();

        $this->assertSame('2026-01', $month->period);
        $this->assertSame('20000.00', $month->target_amount);
        $this->assertTrue($month->status === SavingsMonthStatus::OPEN);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'savings.target.set',
        ]);
    }

    public function test_target_below_the_admin_minimum_is_rejected(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code.0', 'invalid_savings_target');

        $this->assertDatabaseCount('savings_months', 0);
    }

    public function test_target_equal_to_the_minimum_is_accepted(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 10000])
            ->assertOk()
            ->assertJsonPath('data.target_amount', '10000.00');
    }

    public function test_member_can_update_the_target_of_the_open_month(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $member = $this->member();

        $monthId = $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 20000])
            ->assertOk()
            ->json('data.id');

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 25000])
            ->assertOk()
            ->assertJsonPath('data.id', $monthId)
            ->assertJsonPath('data.target_amount', '25000.00');

        $this->assertDatabaseCount('savings_months', 1);
    }

    // ---------------------------------------------------------------------
    // Contributions
    // ---------------------------------------------------------------------

    public function test_platform_charge_is_added_on_top_of_the_amount(): void
    {
        $member = $this->memberWithTarget('20000');

        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.amount', '5100.00')
            ->assertJsonPath('data.contribution.platform_charge', '100.00')
            ->assertJsonPath('data.contribution.net_amount', '5000.00')
            ->assertJsonPath('data.contribution.status', 'pending')
            ->assertJsonPath('data.contribution.savings_month.period', '2026-01')
            ->assertJsonPath('data.savings_month.saved_amount', '0.00')
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.payment.gateway', 'paystack')
            ->assertJsonPath('data.target_met', false);

        $reference = $response->json('data.contribution.reference');

        $this->assertSame('https://checkout.paystack.com/'.$reference, $response->json('data.payment.authorization_url'));
        $this->assertSame('ac_'.$reference, $response->json('data.payment.access_code'));

        $contribution = SavingsContribution::query()->where('reference', $reference)->firstOrFail();

        $this->confirm($member, $contribution);

        $this->assertSame('5000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_the_month_is_only_credited_once_the_payment_is_confirmed(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201)
            ->assertJsonPath('data.target_met', false);

        $this->assertSame('0.00', $member->savingsMonths()->firstOrFail()->savedAmount());

        $contribution = $member->savingsContributions()->firstOrFail();

        $this->confirm($member, $contribution);

        $this->assertSame('5000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_reaching_the_target_flags_it_as_met(): void
    {
        $member = $this->memberWithTarget('15000');

        $contribution = $this->contribute($member, '15000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk()
            ->assertJsonPath('data.contribution.net_amount', '15000.00')
            ->assertJsonPath('data.contribution.status', 'confirmed')
            ->assertJsonPath('data.target_met', true)
            ->assertJsonPath('data.savings_month.remaining_amount', '0.00')
            ->assertJsonPath('message', 'Payment confirmed. Your savings has been credited.');
    }

    public function test_member_can_keep_saving_after_the_target_is_met(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->confirm($member, $this->contribute($member, '15000'));

        $second = $this->contribute($member, '5000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$second->reference.'/verify')
            ->assertOk()
            ->assertJsonPath('data.target_met', true)
            ->assertJsonPath('data.savings_month.period', '2026-01')
            ->assertJsonPath('data.savings_month.status', 'open')
            ->assertJsonPath('data.savings_month.saved_amount', '20000.00');
    }

    public function test_member_can_contribute_without_setting_a_personal_target(): void
    {
        $this->setNow('2026-01-10 09:00:00');
        $member = $this->member('2026-01-05 09:00:00');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.net_amount', '5000.00')
            ->assertJsonPath('data.savings_month.period', '2026-01')
            ->assertJsonPath('data.savings_month.target_amount', null)
            ->assertJsonPath('data.savings_month.status', 'open');
    }

    public function test_member_can_update_target_forward_and_backward(): void
    {
        $member = $this->memberWithTarget('20000');

        // Save 25,000 net into the open month
        $this->confirm($member, $this->contribute($member, '25000'));

        // Forward update (20k -> 50k)
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 50000])
            ->assertOk()
            ->assertJsonPath('data.target_amount', '50000.00')
            ->assertJsonPath('data.target_met', false);

        // Backward update below saved amount (50k -> 15k, still >= global 10k min)
        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 15000])
            ->assertOk()
            ->assertJsonPath('data.target_amount', '15000.00')
            ->assertJsonPath('data.target_met', true);
    }

    public function test_contribution_rounding_down_to_nothing_is_rejected(): void
    {
        $member = $this->memberWithTarget('20000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 0.001])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_contribution_amount');
    }

    public function test_contribution_rejects_a_non_positive_amount(): void
    {
        $member = $this->memberWithTarget('20000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');
    }

    // ---------------------------------------------------------------------
    // Locking
    // ---------------------------------------------------------------------

    public function test_member_can_lock_a_month_once_the_target_is_met(): void
    {
        $member = $this->memberWithTarget('15000');
        $monthId = $member->savingsMonths()->firstOrFail()->id;

        $this->confirm($member, $this->contribute($member, '15000'));

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$monthId.'/lock')
            ->assertOk()
            ->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.lock_type', 'manual');

        $this->assertDatabaseHas('savings_months', [
            'id' => $monthId,
            'status' => 'locked',
            'lock_type' => 'manual',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'savings.month.locked',
        ]);
    }

    public function test_month_cannot_be_locked_before_the_target_is_met(): void
    {
        $member = $this->memberWithTarget('15000');
        $monthId = $member->savingsMonths()->firstOrFail()->id;

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201);

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$monthId.'/lock')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_target_not_met');
    }

    public function test_month_without_a_target_compares_against_global_minimum_on_lock(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $member = $this->member('2026-01-05 09:00:00');
        $month = $this->openMonth($member, 2026, 6, null);

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$month->id.'/lock')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_target_not_met');

        // Crediting >= 10,000 global minimum lets member lock even without personal target
        $this->credit($member, $month, '10000');

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$month->id.'/lock')
            ->assertOk()
            ->assertJsonPath('data.status', 'locked');
    }

    public function test_member_can_lock_month_once_global_minimum_is_saved_even_if_personal_goal_is_higher(): void
    {
        $member = $this->memberWithTarget('50000');
        $monthId = $member->savingsMonths()->firstOrFail()->id;

        $this->confirm($member, $this->contribute($member, '10000'));

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$monthId.'/lock')
            ->assertOk()
            ->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.saved_amount', '10000.00');
    }

    public function test_a_member_cannot_lock_another_members_month(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $owner = $this->memberWithTarget('15000');
        $other = $this->member();
        $monthId = $owner->savingsMonths()->firstOrFail()->id;

        $this->authed($owner)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 15000])
            ->assertStatus(201);

        Auth::forgetGuards();

        $this->authed($other)
            ->postJson(self::MONTHS.'/'.$monthId.'/lock')
            ->assertStatus(404)
            ->assertJsonPath('errors.code.0', 'savings_month_not_found');
    }

    public function test_a_closed_month_cannot_be_locked_again(): void
    {
        $member = $this->memberWithTarget('15000');
        $monthId = $member->savingsMonths()->firstOrFail()->id;

        $this->confirm($member, $this->contribute($member, '15000'));

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$monthId.'/lock')
            ->assertOk();

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$monthId.'/lock')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_month_not_lockable');
    }

    public function test_member_can_lock_early_and_start_saving_for_the_next_month(): void
    {
        $member = $this->memberWithTarget('15000');
        $janId = $member->savingsMonths()->firstOrFail()->id;

        $this->confirm($member, $this->contribute($member, '15000'));

        $this->authed($member)
            ->postJson(self::MONTHS.'/'.$janId.'/lock')
            ->assertOk();

        $febId = $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 15000])
            ->assertOk()
            ->assertJsonPath('data.period', '2026-02')
            ->json('data.id');

        $this->assertNotSame($janId, $febId);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201)
            ->assertJsonPath('data.contribution.savings_month.period', '2026-02')
            ->assertJsonPath('data.savings_month.period', '2026-02');
    }

    // ---------------------------------------------------------------------
    // Deadline / auto-lock
    // ---------------------------------------------------------------------

    public function test_savings_before_the_fifth_of_the_next_month_count_toward_the_previous_month(): void
    {
        $member = $this->memberWithTarget('15000');
        $janId = $member->savingsMonths()->firstOrFail()->id;

        $this->confirm($member, $this->contribute($member, '11000'));

        // 4 February — January is still open, so the payment lands on January.
        $this->setNow('2026-02-04 23:00:00');

        $second = $this->contribute($member, '4000');

        $this->assertSame('2026-01', $second->savingsMonth?->period);

        $this->confirm($member, $second);

        $this->assertDatabaseCount('savings_months', 1);
        $this->assertSame($janId, $member->savingsMonths()->firstOrFail()->id);
        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_a_month_is_closed_on_the_fifth_and_a_new_target_is_required(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->confirm($member, $this->contribute($member, '15000'));

        // 5 February — January's deadline has passed and the auto-lock closes it.
        $this->setNow('2026-02-05 00:30:00');
        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertDatabaseHas('savings_months', [
            'member_id' => $member->id,
            'period' => '2026-01',
            'status' => 'locked',
            'lock_type' => 'auto',
        ]);

        // Next payment automatically opens February without requiring target setup
        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 20000])
            ->assertStatus(201)
            ->assertJsonPath('data.savings_month.period', '2026-02');
    }

    public function test_auto_lock_locks_met_months_and_defaults_unmet_months(): void
    {
        $this->setNow('2026-06-20 06:00:00');

        $met = $this->member();
        $unmet = $this->member();

        $metMonth = $this->openMonth($met, 2026, 6, '15000');
        $this->credit($met, $metMonth, '15000');

        $unmetMonth = $this->openMonth($unmet, 2026, 6, '15000');
        $this->credit($unmet, $unmetMonth, '5000');

        $futureMonth = $this->openMonth($met, 2026, 7, '15000');

        $this->setNow('2026-07-05 06:00:00');

        $this->artisan('savings:close-months')->assertSuccessful();

        $this->assertDatabaseHas('savings_months', [
            'id' => $metMonth->id,
            'status' => 'locked',
            'lock_type' => 'auto',
        ]);

        $this->assertDatabaseHas('savings_months', [
            'id' => $unmetMonth->id,
            'status' => 'defaulted',
            'lock_type' => 'auto',
        ]);

        $this->assertDatabaseHas('savings_months', [
            'id' => $futureMonth->id,
            'status' => 'open',
        ]);
    }

    // ---------------------------------------------------------------------
    // Mid-year joining cut-off
    // ---------------------------------------------------------------------

    public function test_member_approved_late_in_year_still_starts_mandatory_catch_up_in_current_year(): void
    {
        $this->setNow('2026-10-20 09:00:00');
        $member = $this->member('2026-10-01 09:00:00');

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 20000])
            ->assertOk()
            ->assertJsonPath('data.period', '2026-01')
            ->assertJsonPath('data.month_name', 'January');
    }

    public function test_member_cannot_save_into_next_year_while_in_current_year(): void
    {
        $this->setNow('2026-11-15 09:00:00');
        $member = $this->member('2026-01-05 09:00:00');
        $nov = $this->openMonth($member, 2026, 11, '10000');
        $this->credit($member, $nov, '10000');
        $nov->forceFill(['status' => SavingsMonthStatus::LOCKED, 'locked_at' => now()])->save();

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_cycle_not_started');
    }

    public function test_member_approved_on_or_before_the_cutoff_starts_saving_from_the_cycle_start(): void
    {
        $this->setNow('2026-06-15 09:00:00');
        $member = $this->member('2026-03-01 09:00:00');

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 20000])
            ->assertOk()
            ->assertJsonPath('data.period', '2026-01');
    }

    // ---------------------------------------------------------------------
    // Summary and collections
    // ---------------------------------------------------------------------

    public function test_summary_exposes_the_active_month_and_totals(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->confirm($member, $this->contribute($member, '15000'));

        $this->authed($member)
            ->getJson(self::SUMMARY)
            ->assertOk()
            ->assertJsonPath('data.active_month.period', '2026-01')
            ->assertJsonPath('data.active_month.target_met', true)
            ->assertJsonPath('data.next_period', null)
            ->assertJsonPath('data.summary.total_saved', '15000.00')
            ->assertJsonPath('data.summary.total_months', 1)
            ->assertJsonPath('data.settings.minimum_per_payment', '10000.00')
            ->assertJsonPath('data.settings.platform_charge_per_payment', '100.00');
    }

    public function test_summary_suggests_the_next_period_when_no_month_is_open(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $member = $this->member();

        $this->authed($member)
            ->getJson(self::SUMMARY)
            ->assertOk()
            ->assertJsonPath('data.active_month', null)
            ->assertJsonPath('data.next_period.period', '2026-01')
            ->assertJsonPath('data.next_period.month_name', 'January');
    }

    public function test_months_endpoint_is_paginated_and_searchable(): void
    {
        $this->setNow('2026-06-10 09:00:00');
        $member = $this->member();
        $this->openMonth($member, 2026, 5, '15000');
        $this->openMonth($member, 2026, 6, '20000');

        $response = $this->authed($member)
            ->getJson(self::MONTHS.'?per_page=1&search=2026-06')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('data.0.period', '2026-06');

        $this->assertCount(1, $response->json('data'));
    }

    public function test_contributions_endpoint_is_paginated_and_filterable(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->confirm($member, $this->contribute($member, '5000'));
        $this->confirm($member, $this->contribute($member, '6000'));

        $this->authed($member)
            ->getJson(self::CONTRIBUTIONS.'?per_page=1&status=confirmed')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_generated_records_use_uuid_keys(): void
    {
        $member = $this->memberWithTarget('20000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201);

        $pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

        $this->assertMatchesRegularExpression($pattern, (string) $member->savingsMonths()->firstOrFail()->id);
        $this->assertMatchesRegularExpression($pattern, (string) $member->savingsContributions()->firstOrFail()->id);
    }

    public function test_unassigned_member_can_view_summary_with_null_next_period(): void
    {
        $member = $this->member(approvedAt: '2026-10-15 09:00:00', cycleYear: null);

        $this->authed($member)
            ->getJson(self::SUMMARY)
            ->assertOk()
            ->assertJsonPath('data.active_month', null)
            ->assertJsonPath('data.next_period', null);
    }

    public function test_unassigned_member_cannot_set_savings_target(): void
    {
        $member = $this->member(approvedAt: '2026-10-15 09:00:00', cycleYear: null);

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => 20000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_cycle_not_assigned');
    }

    public function test_unassigned_member_cannot_contribute(): void
    {
        $member = $this->member(approvedAt: '2026-10-15 09:00:00', cycleYear: null);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 10000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'savings_cycle_not_assigned');
    }
}
