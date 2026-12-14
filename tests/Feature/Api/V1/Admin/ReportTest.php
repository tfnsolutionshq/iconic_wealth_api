<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private const REPORTS_URL = '/api/v1/admin/reports';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function superAdmin(): User
    {
        $superAdmin = User::factory()->staff()->create();
        $superAdmin->syncRoles([Roles::SUPER_ADMIN]);

        return $superAdmin;
    }

    private function adminWithPermission(): User
    {
        $admin = User::factory()->staff()->create();
        $admin->syncRoles([Roles::ADMIN]);

        return $admin;
    }

    private function createInterestConfig(int $year, User $admin): InterestConfig
    {
        return InterestConfig::create([
            'year' => $year,
            'savings_start' => "{$year}-01-01",
            'savings_end' => "{$year}-11-30",
            'contribution_close' => "{$year}-12-05",
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => $admin->id,
        ]);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson(self::REPORTS_URL)
            ->assertUnauthorized();
    }

    public function test_staff_without_permission_is_forbidden(): void
    {
        $staff = User::factory()->staff()->create(); // No roles

        $this->actingAs($staff)
            ->getJson(self::REPORTS_URL)
            ->assertForbidden();
    }

    public function test_report_eligibility_follows_the_default_limit(): void
    {
        $admin = $this->adminWithPermission();
        $this->createInterestConfig(2026, $admin);
        $cycle = SavingsCycle::query()->create([
            'year' => 2026,
            'minimum_per_payment' => '10000.00',
            'platform_charge_per_payment' => '0.00',
            'mid_year_cutoff_month' => 'September',
            'payout_date' => '2026-12-14',
            'interest_default_limit' => null,
        ]);

        $member = User::factory()->member()->create();
        $month = SavingsMonth::create([
            'member_id' => $member->id,
            'year' => 2026,
            'month' => 1,
            'status' => SavingsMonthStatus::LOCKED,
        ]);
        SavingsContribution::create([
            'savings_month_id' => $month->id,
            'member_id' => $member->id,
            'reference' => 'REF-LIMIT-1',
            'channel' => 'bank_transfer',
            'amount' => 10000,
            'platform_charge' => 0,
            'net_amount' => 10000,
            'status' => SavingsContributionStatus::CONFIRMED,
        ]);
        SavingsMonth::create([
            'member_id' => $member->id,
            'year' => 2026,
            'month' => 2,
            'status' => SavingsMonthStatus::DEFAULTED,
        ]);

        $this->actingAs($admin)
            ->getJson(self::REPORTS_URL.'?year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.interest_eligibility.eligible', 1);

        $cycle->update(['interest_default_limit' => 1]);

        $this->actingAs($admin)
            ->getJson(self::REPORTS_URL.'?year=2026')
            ->assertOk()
            ->assertJsonPath('data.summary.interest_eligibility.forfeited', 1);
    }

    public function test_can_retrieve_platform_report_with_summary_and_member_table(): void
    {
        $admin = $this->adminWithPermission();
        $this->createInterestConfig(2026, $admin);

        // Member 1: Funmilayo Adebayo (8 months saved, paid September, eligible)
        $member1 = User::factory()->member()->create([
            'first_name' => 'Funmilayo',
            'last_name' => 'Adebayo',
            'member_id' => 'IWH-00412',
        ]);
        // 8 locked months (months 1..8)
        for ($m = 1; $m <= 8; $m++) {
            $month = SavingsMonth::create([
                'member_id' => $member1->id,
                'year' => 2026,
                'month' => $m,
                'status' => SavingsMonthStatus::LOCKED,
                'target_amount' => 25000,
            ]);
            SavingsContribution::create([
                'savings_month_id' => $month->id,
                'member_id' => $member1->id,
                'reference' => 'REF-M1-' . $m,
                'channel' => 'bank_transfer',
                'amount' => 25100,
                'platform_charge' => 100,
                'net_amount' => 25000,
                'status' => SavingsContributionStatus::CONFIRMED,
            ]);
        }
        // Month 9 (September) is Open
        SavingsMonth::create([
            'member_id' => $member1->id,
            'year' => 2026,
            'month' => 9,
            'status' => SavingsMonthStatus::OPEN,
            'target_amount' => 25000,
        ]);

        // Member 2: Emeka Nwosu (defaulted in March with 0 saved, September Open, forfeited)
        $member2 = User::factory()->member()->create([
            'first_name' => 'Emeka',
            'last_name' => 'Nwosu',
            'member_id' => 'IWH-00291',
        ]);
        // Defaulted month with 0 saved
        SavingsMonth::create([
            'member_id' => $member2->id,
            'year' => 2026,
            'month' => 3,
            'status' => SavingsMonthStatus::DEFAULTED,
            'target_amount' => 15000,
        ]);
        // Month 9 Open
        SavingsMonth::create([
            'member_id' => $member2->id,
            'year' => 2026,
            'month' => 9,
            'status' => SavingsMonthStatus::OPEN,
            'target_amount' => 15000,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(self::REPORTS_URL . '?year=2026&month=September')
            ->assertOk();

        // 1. Verify response structure & top summary metrics
        $response->assertJsonStructure([
            'success',
            'message',
            'data' => [
                'summary' => [
                    'monthly_compliance' => [
                        'month',
                        'month_name',
                        'paid',
                        'not_paid',
                        'total_members',
                        'compliance_rate',
                    ],
                    'collections' => [
                        'year_total',
                        'month_total',
                        'currency',
                    ],
                    'interest_eligibility' => [
                        'eligible',
                        'forfeited',
                        'total',
                    ],
                    'platform_charges' => [
                        'year_total',
                        'month_total',
                        'currency',
                    ],
                ],
                'filters' => [
                    'year',
                    'month',
                    'month_name',
                    'eligibility',
                    'search',
                ],
                'members',
            ],
            'meta' => [
                'current_page',
                'per_page',
                'last_page',
                'total',
            ],
        ]);

        $response->assertJsonPath('data.filters.year', 2026);
        $response->assertJsonPath('data.filters.month', 9);
        $response->assertJsonPath('data.filters.month_name', 'September');

        $members = collect($response->json('data.members'));
        $funmiRow = $members->firstWhere('member_id', 'IWH-00412');
        $this->assertNotNull($funmiRow);
        $this->assertSame('Funmilayo Adebayo', $funmiRow['member']);
        $this->assertSame('8 of 11', $funmiRow['months_saved_label']);
        $this->assertSame('Open', $funmiRow['month_status']);
        $this->assertSame('Eligible', $funmiRow['interest']);
        $this->assertEquals(200000.0, $funmiRow['total_saved']);

        $emekaRow = $members->firstWhere('member_id', 'IWH-00291');
        $this->assertNotNull($emekaRow);
        $this->assertSame('Emeka Nwosu', $emekaRow['member']);
        $this->assertSame('Forfeited', $emekaRow['interest']);
    }

    public function test_can_filter_report_by_eligibility(): void
    {
        $admin = $this->superAdmin();
        $this->createInterestConfig(2026, $admin);

        $memberEligible = User::factory()->member()->create([
            'first_name' => 'Chioma',
            'last_name' => 'Adeyemi',
        ]);
        $m1 = SavingsMonth::create([
            'member_id' => $memberEligible->id,
            'year' => 2026,
            'month' => 1,
            'status' => SavingsMonthStatus::LOCKED,
            'target_amount' => 10000,
        ]);
        SavingsContribution::create([
            'savings_month_id' => $m1->id,
            'member_id' => $memberEligible->id,
            'reference' => 'REF-CHIOMA',
            'amount' => 10000,
            'platform_charge' => 0,
            'net_amount' => 10000,
            'status' => SavingsContributionStatus::CONFIRMED,
        ]);

        $memberForfeited = User::factory()->member()->create([
            'first_name' => 'Ngozi',
            'last_name' => 'Okafor',
        ]);
        // Defaulted month for memberForfeited
        SavingsMonth::create([
            'member_id' => $memberForfeited->id,
            'year' => 2026,
            'month' => 2,
            'status' => SavingsMonthStatus::DEFAULTED,
            'target_amount' => 10000,
        ]);

        // Filter eligible only
        $resEligible = $this->actingAs($admin)
            ->getJson(self::REPORTS_URL . '?year=2026&eligibility=eligible')
            ->assertOk();

        $namesEligible = collect($resEligible->json('data.members'))->pluck('member');
        $this->assertContains('Chioma Adeyemi', $namesEligible);
        $this->assertNotContains('Ngozi Okafor', $namesEligible);

        // Filter forfeited only
        $resForfeited = $this->actingAs($admin)
            ->getJson(self::REPORTS_URL . '?year=2026&eligibility=forfeited')
            ->assertOk();

        $namesForfeited = collect($resForfeited->json('data.members'))->pluck('member');
        $this->assertContains('Ngozi Okafor', $namesForfeited);
        $this->assertNotContains('Chioma Adeyemi', $namesForfeited);
    }

    public function test_can_search_report_members(): void
    {
        $admin = $this->superAdmin();

        $member1 = User::factory()->member()->create([
            'first_name' => 'Bisola',
            'last_name' => 'Akande',
            'member_id' => 'IWH-00733',
        ]);
        SavingsMonth::create([
            'member_id' => $member1->id,
            'year' => 2026,
            'month' => 1,
            'status' => SavingsMonthStatus::OPEN,
            'target_amount' => 10000,
        ]);

        $member2 = User::factory()->member()->create([
            'first_name' => 'Chidi',
            'last_name' => 'Eze',
            'member_id' => 'IWH-00118',
        ]);
        SavingsMonth::create([
            'member_id' => $member2->id,
            'year' => 2026,
            'month' => 1,
            'status' => SavingsMonthStatus::OPEN,
            'target_amount' => 10000,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(self::REPORTS_URL . '?year=2026&search=00733')
            ->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame('Bisola Akande', $response->json('data.members.0.member'));
    }

    public function test_empty_report_when_year_has_no_savings_participants(): void
    {
        $admin = $this->superAdmin();

        // Member exists in 2026
        $member = User::factory()->member()->create();
        SavingsMonth::create([
            'member_id' => $member->id,
            'year' => 2026,
            'month' => 1,
            'status' => SavingsMonthStatus::OPEN,
            'target_amount' => 10000,
        ]);

        // Querying year 2024 (where no one saved and no config was created)
        $response = $this->actingAs($admin)
            ->getJson(self::REPORTS_URL . '?year=2024')
            ->assertOk();

        $response->assertJsonPath('data.summary.interest_eligibility.eligible', null);
        $response->assertJsonPath('data.summary.interest_eligibility.forfeited', null);
        $response->assertJsonPath('data.summary.monthly_compliance.total_members', 0);
        $this->assertEmpty($response->json('data.members'));
    }
}
