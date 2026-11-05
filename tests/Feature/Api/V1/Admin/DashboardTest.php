<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private const DASHBOARD_URL = '/api/v1/admin/dashboard';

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

    public function test_interest_eligibility_is_null_when_no_config_exists(): void
    {
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)
            ->getJson(self::DASHBOARD_URL . '?year=2026')
            ->assertOk();

        $response->assertJsonPath('data.interest_eligibility.eligible', null);
        $response->assertJsonPath('data.interest_eligibility.forfeited', null);
    }

    public function test_interest_eligibility_is_null_when_calculation_has_not_been_run(): void
    {
        $admin = $this->superAdmin();

        InterestConfig::create([
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => $admin->id,
            'calculation_run_at' => null,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(self::DASHBOARD_URL . '?year=2026')
            ->assertOk();

        $response->assertJsonPath('data.interest_eligibility.eligible', null);
        $response->assertJsonPath('data.interest_eligibility.forfeited', null);
    }

    public function test_interest_eligibility_returns_accurate_figures_when_calculation_has_been_made(): void
    {
        $admin = $this->superAdmin();

        $config = InterestConfig::create([
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => $admin->id,
            'calculation_run_at' => now(),
        ]);

        $member1 = User::factory()->member()->create();
        $member2 = User::factory()->member()->create();
        $member3 = User::factory()->member()->create();
        $member4 = User::factory()->member()->create();

        // 2 eligible entries
        InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member1->id,
            'total_contributions' => 50000,
            'share_percent' => 25,
            'interest_amount' => 2500,
            'status' => InterestEntryStatus::ELIGIBLE,
        ]);
        InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member2->id,
            'total_contributions' => 50000,
            'share_percent' => 25,
            'interest_amount' => 2500,
            'status' => InterestEntryStatus::ELIGIBLE,
        ]);

        // 1 forfeited entry
        InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member3->id,
            'total_contributions' => 20000,
            'share_percent' => 10,
            'interest_amount' => 0,
            'status' => InterestEntryStatus::FORFEITED,
            'forfeiture_reason' => 'March closed with nothing saved',
        ]);

        // 1 exception entry (granted by super admin, counts as eligible for payout)
        InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member4->id,
            'total_contributions' => 30000,
            'share_percent' => 15,
            'interest_amount' => 1500,
            'status' => InterestEntryStatus::EXCEPTION,
            'exception_granted' => true,
            'exception_granted_by_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(self::DASHBOARD_URL . '?year=2026')
            ->assertOk();

        // 2 eligible + 1 exception = 3 eligible, 1 forfeited
        $response->assertJsonPath('data.interest_eligibility.eligible', 3);
        $response->assertJsonPath('data.interest_eligibility.forfeited', 1);
    }
}

