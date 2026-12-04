<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PayoutJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);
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

    private function payout(InterestConfig $config, User $member, InterestPayoutStatus $status): InterestPayout
    {
        $entry = InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member->id,
            'total_contributions' => '10000.00',
            'share_percent' => '100.0000',
            'applied_rate' => '10.00',
            'interest_amount' => '0.00',
            'status' => InterestEntryStatus::ELIGIBLE,
        ]);

        return InterestPayout::create([
            'interest_config_id' => $config->id,
            'interest_entry_id' => $entry->id,
            'member_id' => $member->id,
            'savings_amount' => '10000.00',
            'interest_amount' => '0.00',
            'total_payout' => '10000.00',
            'status' => $status,
        ]);
    }

    /**
     * @param  list<bool>  $completed
     */
    private function assertJourney(User $member, array $completed, ?int $activeStep, string $savingDescription): void
    {
        $steps = $this->actingAs($member, 'sanctum')
            ->getJson('/api/v1/savings')
            ->assertOk()
            ->json('data.payout_journey.steps');

        $this->assertSame($completed, array_column($steps, 'completed'));
        $this->assertSame(
            array_map(fn (int $step): bool => $step === $activeStep, [1, 2, 3, 4]),
            array_column($steps, 'active')
        );
        $this->assertSame($savingDescription, $steps[0]['description']);
    }

    public function test_november_is_shown_as_open_in_early_december(): void
    {
        Carbon::setTestNow('2026-12-04 10:00:00');

        $this->assertJourney($this->member(), [false, false, false, false], 1, 'January–November · November open');
    }

    public function test_saving_year_completes_when_november_closes(): void
    {
        Carbon::setTestNow('2026-12-05 00:00:00');

        $this->assertJourney($this->member(), [true, false, false, false], 2, 'January–November · closed');
    }

    public function test_steps_follow_the_interest_status_and_the_members_own_payout(): void
    {
        Carbon::setTestNow('2026-12-06 10:00:00');
        $member = $this->member();
        $closed = 'January–November · closed';
        $config = $this->config($member, InterestConfigStatus::DRAFT);

        $this->assertJourney($member, [true, false, false, false], 2, $closed);

        $config->update(['status' => InterestConfigStatus::SUBMITTED]);
        $this->assertJourney($member, [true, true, false, false], 3, $closed);

        $config->update(['status' => InterestConfigStatus::APPROVED]);
        $payout = $this->payout($config, $member, InterestPayoutStatus::PENDING);
        $this->assertJourney($member, [true, true, true, false], 4, $closed);

        $payout->update(['status' => InterestPayoutStatus::PAID]);
        $this->assertJourney($member, [true, true, true, true], null, $closed);

        // Another member's payment does not complete this member's payout day
        $this->assertJourney($this->member(), [true, true, true, false], 4, $closed);
    }

    public function test_later_steps_wait_while_saving_is_still_open(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $member = $this->member();
        $this->config($member, InterestConfigStatus::SUBMITTED);

        $this->assertJourney($member, [false, false, false, false], 1, 'January–November · November open');
    }
}
