<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Actions\Admin\GetContributionExtremesAction;
use App\Enums\SavingsContributionStatus;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContributionExtremesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/savings/contribution-extremes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staffWithRole(?string $role): User
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles($role === null ? [] : [$role]);

        return $staff;
    }

    private function authed(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('test')->plainTextToken);
    }

    private function contribute(string $first, string $last, int $year, array $netAmounts, string $status = 'confirmed'): User
    {
        $member = User::factory()->member()->create([
            'status' => 'active',
            'first_name' => $first,
            'last_name' => $last,
        ]);

        foreach ($netAmounts as $i => $net) {
            $month = SavingsMonth::query()->create([
                'member_id' => $member->id,
                'year' => $year,
                'month' => $i + 1,
                'period' => sprintf('%d-%02d', $year, $i + 1),
                'status' => 'locked',
            ]);

            SavingsContribution::query()->create([
                'member_id' => $member->id,
                'savings_month_id' => $month->id,
                'reference' => 'IWH-TEST-'.strtoupper(bin2hex(random_bytes(4))),
                'amount' => $net + 100,
                'platform_charge' => 100,
                'net_amount' => $net,
                'channel' => 'card',
                'status' => $status,
            ]);
        }

        return $member;
    }

    public function test_requires_authentication(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_forbidden_without_permission(): void
    {
        $this->authed($this->staffWithRole(null))->getJson(self::URL)->assertForbidden();
    }

    public function test_returns_highest_and_lowest_member_totals(): void
    {
        $year = (int) now()->year;
        $this->contribute('Ada', 'Big', $year, [30000, 30000]);
        $this->contribute('Bola', 'Mid', $year, [20000]);
        $this->contribute('Chi', 'Small', $year, [5000]);
        // Pending contributions must not count.
        $this->contribute('Dee', 'Pending', $year, [1000], SavingsContributionStatus::PENDING->value);
        // Other years must not count.
        $this->contribute('Eve', 'Old', $year - 1, [999999]);

        $response = $this->authed($this->staffWithRole(Roles::SUPER_ADMIN))->getJson(self::URL);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.year', $year)
            ->assertJsonPath('data.highest.name', 'Ada Big')
            ->assertJsonPath('data.highest.amount', '60000.00')
            ->assertJsonPath('data.lowest.name', 'Chi Small')
            ->assertJsonPath('data.lowest.amount', '5000.00')
            ->assertJsonPath('errors', null);
    }

    public function test_year_filter_is_applied(): void
    {
        $this->contribute('Ada', 'Big', 2026, [30000]);
        $this->contribute('Chi', 'Small', 2026, [5000]);
        $this->contribute('Eve', 'Old', 2025, [7000]);

        $admin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($admin)->getJson(self::URL.'?year=2026')
            ->assertOk()
            ->assertJsonPath('data.year', 2026)
            ->assertJsonPath('data.highest.name', 'Ada Big')
            ->assertJsonPath('data.lowest.name', 'Chi Small');

        $this->authed($admin)->getJson(self::URL.'?year=2025')
            ->assertOk()
            ->assertJsonPath('data.highest.name', 'Eve Old')
            ->assertJsonPath('data.lowest.name', 'Eve Old');
    }

    public function test_invalid_year_is_rejected(): void
    {
        $this->authed($this->staffWithRole(Roles::SUPER_ADMIN))
            ->getJson(self::URL.'?year=abc')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_returns_nulls_when_nothing_contributed(): void
    {
        $this->authed($this->staffWithRole(Roles::SUPER_ADMIN))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.highest', null)
            ->assertJsonPath('data.lowest', null);
    }

    public function test_action_returns_names_and_amounts_only(): void
    {
        $this->contribute('Ada', 'Big', 2026, [1000]);

        $result = app(GetContributionExtremesAction::class)->execute(2026);

        $this->assertSame(['name', 'amount'], array_keys($result['highest']));
        $this->assertSame('1000.00', $result['lowest']['amount']);
    }
}
