<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InterestEligibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);
        Carbon::setTestNow('2026-03-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function member(): User
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function save(User $member, int $month, ?string $amount, SavingsMonthStatus $status): void
    {
        $savingsMonth = SavingsMonth::create([
            'member_id' => $member->id,
            'year' => 2026,
            'month' => $month,
            'period' => sprintf('2026-%02d', $month),
            'target_amount' => '10000.00',
            'status' => $status,
        ]);

        if ($amount === null) {
            return;
        }

        SavingsContribution::create([
            'member_id' => $member->id,
            'savings_month_id' => $savingsMonth->id,
            'reference' => "IWH-ELG-{$member->id}-{$month}",
            'amount' => $amount,
            'net_amount' => $amount,
            'platform_charge' => '0.00',
            'channel' => 'paystack',
            'status' => SavingsContributionStatus::CONFIRMED,
            'confirmed_at' => Carbon::create(2026, $month, 2),
        ]);
    }

    private function config(User $maker, InterestConfigStatus $status): InterestConfig
    {
        return InterestConfig::create([
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 10.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
            'status' => $status,
            'created_by_id' => $maker->id,
        ]);
    }

    private function assertEligibility(User $member, bool $eligible, ?string $reason, bool $isFinal): void
    {
        $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/savings')
            ->assertOk()
            ->assertJsonPath('data.interest_eligibility.year', 2026)
            ->assertJsonPath('data.interest_eligibility.eligible', $eligible)
            ->assertJsonPath('data.interest_eligibility.status', $eligible ? 'eligible' : 'forfeited')
            ->assertJsonPath('data.interest_eligibility.reason', $reason)
            ->assertJsonPath('data.interest_eligibility.is_final', $isFinal);
    }

    public function test_member_with_nothing_saved_is_not_eligible(): void
    {
        $this->assertEligibility($this->member(), false, 'No confirmed savings in 2026', false);
    }

    public function test_member_saving_on_time_is_provisionally_eligible(): void
    {
        $member = $this->member();
        $this->save($member, 1, '10000.00', SavingsMonthStatus::LOCKED);

        $this->assertEligibility($member, true, null, false);
    }

    public function test_a_missed_month_forfeits_interest(): void
    {
        $member = $this->member();
        $this->save($member, 1, '10000.00', SavingsMonthStatus::LOCKED);
        $this->save($member, 2, null, SavingsMonthStatus::DEFAULTED);

        $this->assertEligibility($member, false, 'Missed February', false);
    }

    public function test_the_approved_entry_is_final(): void
    {
        $member = $this->member();
        $this->save($member, 1, '10000.00', SavingsMonthStatus::LOCKED);
        $config = $this->config($member, InterestConfigStatus::SUBMITTED);
        $config->update(['calculation_run_at' => now()]);

        InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member->id,
            'total_contributions' => '10000.00',
            'share_percent' => '0.0000',
            'applied_rate' => '10.00',
            'interest_amount' => '0.00',
            'status' => InterestEntryStatus::FORFEITED,
            'forfeiture_reason' => 'Missed March',
        ]);

        // Unapproved figures are not shown to the member
        $this->assertEligibility($member, true, null, false);

        $config->update(['status' => InterestConfigStatus::APPROVED]);

        $this->assertEligibility($member, false, 'Missed March', true);
    }
}
