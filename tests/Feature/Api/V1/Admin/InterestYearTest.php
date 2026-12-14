<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InterestYearTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/interest/year/2025';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role, array $attributes = []): User
    {
        $staff = User::factory()->staff()->create($attributes);
        $staff->syncRoles([$role]);

        return $staff;
    }

    private function actingWithToken(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('test', ['*'])->plainTextToken);
    }

    private function config(InterestConfigStatus $status): InterestConfig
    {
        $maker = $this->staff(Roles::ADMIN, ['first_name' => 'Adaeze', 'last_name' => 'Okafor']);
        $checker = $this->staff(Roles::SUPER_ADMIN, ['first_name' => 'Olumide', 'last_name' => 'Bakare']);

        return InterestConfig::query()->create([
            'year' => 2025,
            'savings_start' => '2025-01-01',
            'savings_end' => '2025-11-30',
            'contribution_close' => '2025-12-05',
            'rate' => '10.00',
            'status' => $status,
            'created_by_id' => $maker->id,
            'submitted_by_id' => $maker->id,
            'reviewed_by_id' => $checker->id,
            'reviewed_at' => '2025-12-13 10:00:00',
            'calculation_run_at' => '2025-12-06 10:00:00',
        ]);
    }

    private function entry(
        InterestConfig $config,
        string $firstName,
        string $savings,
        string $interest,
        ?InterestPayoutStatus $payoutStatus,
        InterestEntryStatus $status = InterestEntryStatus::ELIGIBLE,
    ): void {
        $member = User::factory()->member()->create(['first_name' => $firstName, 'last_name' => 'Member']);

        $entry = InterestEntry::query()->create([
            'interest_config_id' => $config->id,
            'member_id' => $member->id,
            'total_contributions' => $savings,
            'share_percent' => '0',
            'applied_rate' => '10.00',
            'interest_amount' => $interest,
            'status' => $status,
        ]);

        if ($payoutStatus === null) {
            return;
        }

        InterestPayout::query()->create([
            'interest_config_id' => $config->id,
            'interest_entry_id' => $entry->id,
            'member_id' => $member->id,
            'savings_amount' => $savings,
            'interest_amount' => $interest,
            'total_payout' => bcadd($savings, $interest, 2),
            'status' => $payoutStatus,
        ]);
    }

    public function test_returns_the_year_summary_and_member_calculations(): void
    {
        $config = $this->config(InterestConfigStatus::DISBURSING);
        $this->entry($config, 'Chidi', '495000.00', '49500.00', InterestPayoutStatus::PAID);
        $this->entry($config, 'Funmilayo', '259000.00', '25900.00', InterestPayoutStatus::PAID);
        $this->entry($config, 'Emeka', '116000.00', '11600.00', InterestPayoutStatus::FAILED);
        $this->entry($config, 'Bisola', '5000.00', '0.00', null, InterestEntryStatus::FORFEITED);

        $response = $this->actingWithToken($this->staff(Roles::FINANCE))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.year', 2025)
            ->assertJsonPath('data.rate', '10.00')
            ->assertJsonPath('data.interest_default_limit', null)
            ->assertJsonPath('data.eligible_members', 3)
            ->assertJsonPath('data.forfeited_members', 1)
            ->assertJsonPath('data.eligible_contributions', '870000.00')
            ->assertJsonPath('data.total_interest', '87000.00')
            ->assertJsonPath('data.paid_out', '829400.00')
            ->assertJsonPath('data.approval.prepared_by.name', 'Adaeze Okafor')
            ->assertJsonPath('data.approval.approved_by.name', 'Olumide Bakare')
            ->assertJsonPath('data.payout_batch.batch_code', 'PB-2025-12')
            ->assertJsonPath('data.payout_batch.failed_count', 1)
            ->assertJsonPath('data.members.0.total_payout', '544500.00')
            ->assertJsonPath('data.members.0.payout_status', 'paid')
            ->assertJsonPath('data.members.3.total_payout', null)
            ->assertJsonPath('data.members.3.payout_status', null)
            ->assertJsonPath('meta.total', 4);

        $this->assertTrue(Str::isUuid($response->json('data.members.0.id')));
    }

    public function test_members_are_paginated_searchable_and_filterable(): void
    {
        $config = $this->config(InterestConfigStatus::DISBURSING);
        $this->entry($config, 'Chidi', '495000.00', '49500.00', InterestPayoutStatus::PAID);
        $this->entry($config, 'Emeka', '116000.00', '11600.00', InterestPayoutStatus::FAILED);

        $this->actingWithToken($this->staff(Roles::ADMIN))
            ->getJson(self::URL.'?per_page=1')
            ->assertJsonCount(1, 'data.members')
            ->assertJsonPath('meta.last_page', 2);

        $this->getJson(self::URL.'?search=Emeka+Member')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.members.0.member.name', 'Emeka Member')
            ->assertJsonPath('data.eligible_members', 2);

        $this->getJson(self::URL.'?status=failed')->assertJsonPath('meta.total', 1);
        $this->getJson(self::URL.'?eligibility=forfeited')->assertJsonPath('meta.total', 0);
        $this->getJson(self::URL.'?status=unknown')->assertUnprocessable();
    }

    public function test_a_rejected_year_has_no_approver_or_batch(): void
    {
        $config = $this->config(InterestConfigStatus::REJECTED);
        $this->entry($config, 'Chidi', '495000.00', '49500.00', null);

        $this->actingWithToken($this->staff(Roles::ADMIN))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.approval.approved_by', null)
            ->assertJsonPath('data.payout_batch', null)
            ->assertJsonPath('data.paid_out', '0.00')
            ->assertJsonPath('data.members.0.total_payout', '544500.00');
    }

    public function test_uncalculated_year_has_no_figures_or_members(): void
    {
        $config = $this->config(InterestConfigStatus::DRAFT);
        $config->update(['calculation_run_at' => null]);

        $this->actingWithToken($this->staff(Roles::ADMIN))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.eligible_members', null)
            ->assertJsonPath('data.total_interest', null)
            ->assertJsonPath('data.members', [])
            ->assertJsonPath('meta.total', 0);
    }

    public function test_year_without_configuration_is_not_found(): void
    {
        $this->actingWithToken($this->staff(Roles::ADMIN))
            ->getJson('/api/v1/admin/interest/year/2019')
            ->assertNotFound();
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_staff_without_interest_permission_are_forbidden(): void
    {
        $this->actingWithToken($this->staff(Roles::SUPPORT))
            ->getJson(self::URL)
            ->assertForbidden();
    }
}
