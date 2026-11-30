<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\PayoutBankAccount;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemberDetailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Carbon::setTestNow('2026-09-28 12:00:00');
    }

    private function actingAsRole(string $role): static
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles([$role]);

        return $this->withHeader('Authorization', 'Bearer '.$staff->createToken('test', ['*'])->plainTextToken);
    }

    private function memberWithSavings(): User
    {
        $member = User::factory()->member()->create([
            'dob' => '1988-04-14',
            'approved_at' => '2025-01-14 09:00:00',
        ]);

        PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'bank_name' => 'GTBank',
            'account_number' => '0123456789',
            'account_name' => 'FUNMILAYO ADEBAYO',
        ]);

        foreach (range(1, 9) as $number) {
            $month = SavingsMonth::query()->create([
                'member_id' => $member->id,
                'year' => 2026,
                'month' => $number,
                'target_amount' => '25000.00',
                'status' => $number === 9 ? SavingsMonthStatus::OPEN : SavingsMonthStatus::LOCKED,
            ]);

            SavingsContribution::query()->create([
                'member_id' => $member->id,
                'savings_month_id' => $month->id,
                'reference' => 'IWH-C-'.Str::upper(Str::random(8)),
                'amount' => '25100.00',
                'platform_charge' => '100.00',
                'net_amount' => '25000.00',
                'channel' => 'paystack',
                'status' => SavingsContributionStatus::CONFIRMED,
                'confirmed_at' => now(),
            ]);
        }

        return $member;
    }

    public function test_admin_sees_the_full_member_record(): void
    {
        $member = $this->memberWithSavings();

        $response = $this->actingAsRole(Roles::ADMIN)
            ->getJson("/api/v1/admin/members/{$member->id}")
            ->assertOk()
            ->assertJsonPath('data.age', 38)
            ->assertJsonPath('data.payout_account.bank_name', 'GTBank')
            ->assertJsonPath('data.payout_account.account_number_last_four', '6789')
            ->assertJsonPath('data.payout_account.account_number_masked', '******6789')
            ->assertJsonPath('data.savings_year.year', 2026)
            ->assertJsonPath('data.savings_year.total_saved', '225000.00')
            ->assertJsonPath('data.savings_year.monthly_target', '25000.00')
            ->assertJsonPath('data.savings_year.months_saved', 8)
            ->assertJsonPath('data.savings_year.total_months', 11)
            ->assertJsonPath('data.savings_year.current_month.month', 9)
            ->assertJsonPath('data.savings_year.interest.status', 'not_configured')
            ->assertJsonCount(12, 'data.savings_year.months')
            ->assertJsonPath('data.savings_year.months.11.is_payout_month', true)
            ->assertJsonCount(5, 'data.recent_transactions')
            ->assertJsonPath('data.recent_transactions.0.platform_charge', '100.00')
            ->assertJsonPath('data.recent_transactions.0.status', 'successful');

        $this->assertStringStartsWith('2025-01-14', $response->json('data.joined_at'));
        $this->assertTrue(Str::isUuid($response->json('data.recent_transactions.0.id')));
        $this->assertStringNotContainsString('0123456789', $response->getContent());
    }

    public function test_interest_is_pending_until_the_calculation_is_run(): void
    {
        $member = $this->memberWithSavings();

        $config = InterestConfig::query()->create([
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => '10.00',
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => User::factory()->staff()->create()->id,
        ]);

        $url = "/api/v1/admin/members/{$member->id}";

        $this->actingAsRole(Roles::ADMIN)
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.savings_year.interest.status', 'pending_calculation')
            ->assertJsonPath('data.savings_year.interest.label', 'Pending calculation')
            ->assertJsonPath('data.savings_year.interest.reason', null);

        $this->postJson("/api/v1/admin/interest/{$config->id}/calculate")->assertOk();

        // The fixture confirms every month on 28 September, so earlier months are late
        $this->getJson($url)
            ->assertJsonPath('data.savings_year.interest.status', 'forfeited')
            ->assertJsonPath('data.savings_year.interest.reason', 'Paid January to August after the 5th');
    }

    public function test_support_does_not_see_transactions(): void
    {
        $member = $this->memberWithSavings();

        $this->actingAsRole(Roles::SUPPORT)
            ->getJson("/api/v1/admin/members/{$member->id}")
            ->assertOk()
            ->assertJsonPath('data.recent_transactions', null)
            ->assertJsonPath('data.savings_year.months_saved', 8);

        $this->getJson("/api/v1/admin/members/{$member->id}/transactions")->assertForbidden();
    }

    public function test_transactions_are_paginated_filterable_and_searchable(): void
    {
        $member = $this->memberWithSavings();
        $reference = $member->savingsContributions()->value('reference');
        $url = "/api/v1/admin/members/{$member->id}/transactions";

        $this->actingAsRole(Roles::ADMIN)
            ->getJson($url.'?per_page=4')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.total', 9)
            ->assertJsonPath('meta.last_page', 3);

        $this->getJson($url.'?search='.$reference)->assertJsonPath('meta.total', 1);
        $this->getJson($url.'?status=successful')->assertJsonPath('meta.total', 9);
        $this->getJson($url.'?status=failed')->assertJsonPath('meta.total', 0);
        $this->getJson($url.'?from=2026-09-29')->assertJsonPath('meta.total', 0);
        $this->getJson($url.'?per_page=101')->assertUnprocessable();
    }

    public function test_guests_cannot_view_member_records(): void
    {
        $member = User::factory()->member()->create();

        $this->getJson("/api/v1/admin/members/{$member->id}")->assertUnauthorized();
        $this->getJson("/api/v1/admin/members/{$member->id}/transactions")->assertUnauthorized();
    }
}
