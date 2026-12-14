<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Actions\Admin\Interest\InterestFormula;
use App\Actions\Admin\Interest\InterestRangeHelper;
use App\Enums\InterestConfigStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\InterestConfigRange;
use App\Models\InterestEntry;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InterestFormulaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function superAdmin(): User
    {
        $user = User::factory()->staff()->create();
        $user->assignRole(Roles::SUPER_ADMIN);

        return $user;
    }

    private function config(User $creator, array $attributes = []): InterestConfig
    {
        return InterestConfig::create($attributes + [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate_type' => 'fixed',
            'rate' => 12,
            'rounding' => 'kobo',
            'applies_to' => 'all',
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => $creator->id,
        ]);
    }

    private function pay(User $member, int $month, string $amount, ?string $paidAt): void
    {
        $savingsMonth = SavingsMonth::firstOrCreate(
            ['member_id' => $member->id, 'year' => 2026, 'month' => $month],
            ['status' => SavingsMonthStatus::LOCKED],
        );

        SavingsContribution::create([
            'savings_month_id' => $savingsMonth->id,
            'member_id' => $member->id,
            'reference' => 'INT-'.uniqid('', true),
            'channel' => 'card',
            'amount' => $amount,
            'platform_charge' => 0,
            'net_amount' => $amount,
            'status' => SavingsContributionStatus::CONFIRMED,
            'confirmed_at' => $paidAt,
        ]);
    }

    private function interestFor(User $member, InterestConfig $config): InterestEntry
    {
        $this->actingAs($this->superAdmin())
            ->postJson("/api/v1/admin/interest/{$config->id}/calculate")
            ->assertOk();

        return InterestEntry::where('member_id', $member->id)->sole();
    }

    public function test_months_held_follow_the_payment_date(): void
    {
        $months = fn (int $month, string $paidAt): int => InterestFormula::monthsHeld(2026, $month, Carbon::parse($paidAt));

        $this->assertSame(10, $months(1, '2026-01-10'));
        // On time although the deadline falls in the next month
        $this->assertSame(10, $months(1, '2026-02-05 22:00'));
        $this->assertSame(1, $months(10, '2026-11-03'));
        // November is past the last interest month
        $this->assertSame(0, $months(11, '2026-12-03'));
        $this->assertSame(0, $months(10, '2026-11-10'));
        // Late or catch-up: from when the money arrived
        $this->assertSame(9, $months(1, '2026-02-06'));
        $this->assertSame(2, $months(1, '2026-09-15'));
        $this->assertSame(0, $months(1, '2026-12-01'));
        $this->assertSame(0, $months(10, '2027-01-02'));
        $this->assertSame(10, InterestFormula::monthsHeld(2026, 1, null));
    }

    public function test_each_monthly_payment_earns_for_the_months_it_is_held(): void
    {
        $member = User::factory()->member()->create();

        foreach (range(1, 11) as $month) {
            $this->pay($member, $month, '100000', sprintf('2026-%02d-10 10:00:00', $month));
        }

        $entry = $this->interestFor($member, $this->config($this->superAdmin()));

        // 100,000 × (10 + 9 + … + 1) × 12% × 30 ÷ 365; November is saved but earns nothing
        $this->assertSame('1100000.00', $entry->total_contributions);
        $this->assertSame('1000000.00', $entry->interest_contributions);
        $this->assertSame('5500000.00', $entry->amount_months);
        $this->assertSame('54246.58', $entry->interest_amount);
    }

    public function test_catch_up_money_earns_only_from_when_it_was_paid(): void
    {
        $member = User::factory()->member()->create();
        $this->pay($member, 1, '100000', '2026-09-15 10:00:00');

        $entry = $this->interestFor($member, $this->config($this->superAdmin()));

        // Two months: September and October
        $this->assertSame('1972.60', $entry->interest_amount);
    }

    public function test_a_bulk_november_payment_earns_nothing_and_does_not_raise_the_tier(): void
    {
        $member = User::factory()->member()->create();
        $this->pay($member, 1, '100000', '2026-01-10 10:00:00');
        $this->pay($member, 11, '900000', '2026-11-10 10:00:00');

        $config = $this->config($this->superAdmin(), ['rate_type' => 'range', 'rate' => null]);

        foreach ([[1000, 200000, 5], [200001, 2000000, 20]] as [$from, $to, $rate]) {
            InterestConfigRange::create(['interest_config_id' => $config->id, 'from_amount' => $from, 'to_amount' => $to, 'rate' => $rate]);
        }

        $entry = $this->interestFor($member, $config);

        // All of it is paid back, but only January's 100,000 earns, at its own tier
        $this->assertSame('1000000.00', $entry->total_contributions);
        $this->assertSame('100000.00', $entry->interest_contributions);
        $this->assertSame('5.00', $entry->applied_rate);
        $this->assertSame('4109.59', $entry->interest_amount);
    }

    public function test_the_admin_can_move_the_last_interest_month(): void
    {
        SavingsCycle::query()->create([
            'year' => 2026,
            'minimum_per_payment' => '10000.00',
            'platform_charge_per_payment' => '0.00',
            'mid_year_cutoff_month' => 'September',
            'payout_date' => '2026-12-14',
            'interest_last_month' => 11,
        ]);
        $member = User::factory()->member()->create();
        $this->pay($member, 11, '100000', '2026-11-10 10:00:00');

        $entry = $this->interestFor($member, $this->config($this->superAdmin()));

        $this->assertSame('986.30', $entry->interest_amount);
    }

    public function test_an_amount_between_two_tiers_belongs_to_the_lower_one(): void
    {
        $config = $this->config($this->superAdmin(), ['rate_type' => 'range', 'rate' => null]);

        foreach ([[1000, 100000, 5], [100001, 200000, 8]] as [$from, $to, $rate]) {
            InterestConfigRange::create(['interest_config_id' => $config->id, 'from_amount' => $from, 'to_amount' => $to, 'rate' => $rate]);
        }

        $rate = fn (string $amount): string => InterestRangeHelper::resolveRateForAmount($amount, $config->load('ranges'));

        $this->assertSame('5.00', $rate('100000.50'));
        $this->assertSame('8.00', $rate('100001.00'));
        // Outside the tiers altogether is still no interest
        $this->assertSame('0.00', $rate('999.99'));
        $this->assertSame('0.00', $rate('200000.01'));
    }

    public function test_figures_from_the_previous_formula_cannot_be_approved(): void
    {
        $config = $this->config($this->superAdmin(), ['status' => InterestConfigStatus::SUBMITTED]);

        InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => User::factory()->member()->create()->id,
            'total_contributions' => '100000.00',
            'share_percent' => 100,
            'applied_rate' => 12,
            'interest_amount' => '12000.00',
            'status' => 'eligible',
        ]);

        $response = $this->actingAs($this->superAdmin())
            ->postJson("/api/v1/admin/interest/{$config->id}/approve")
            ->assertStatus(422);

        $this->assertStringContainsString('previous interest formula', $response->json('message'));
        $this->assertSame(InterestConfigStatus::SUBMITTED, $config->fresh()->status);
    }

    public function test_interest_uses_the_day_counts_set_for_the_year(): void
    {
        // No cycle for the year: 30 days a month over 365
        $this->assertSame('9041.0958904109', InterestFormula::interest('1100000', '10', 2026));

        SavingsCycle::query()->updateOrCreate(['year' => 2026], [
            'minimum_per_payment' => '10000.00',
            'platform_charge_per_payment' => '0.00',
            'mid_year_cutoff_month' => 'September',
            'payout_date' => '2026-12-14',
            'interest_days_per_month' => 30,
            'interest_days_per_year' => 360,
        ]);

        $this->assertSame('9166.6666666666', InterestFormula::interest('1100000', '10', 2026));
    }
}
