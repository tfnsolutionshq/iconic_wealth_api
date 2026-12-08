<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\PlatformSetting;
use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Shared setup for the bank transfer tests: a 2026 savings cycle (minimum
 * 10,000, platform charge 100), a configured company account and a clock fixed
 * in January.
 */
trait BankTransferTestHelpers
{
    protected const TRANSFERS = '/api/v1/savings/bank-transfers';

    protected const ADMIN_TRANSFERS = '/api/v1/admin/bank-transfers';

    protected const ACCOUNT = '/api/v1/admin/settings/company-bank-account';

    protected function setUpBankTransfers(string $now = '2026-01-10 09:00:00'): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);

        SavingsCycle::query()->firstOrCreate(
            ['year' => 2026],
            [
                'minimum_per_payment' => '10000.00',
                'platform_charge_per_payment' => '100.00',
                'mid_year_cutoff_month' => 'September',
                'payout_date' => '2026-12-14',
            ]
        );

        PlatformSetting::query()->create([
            'key' => 'company_bank_account',
            'value' => [
                'bank_name' => 'Access Bank',
                'account_number' => '0123456789',
                'account_name' => 'Iconic Wealth Hub',
            ],
        ]);

        Carbon::setTestNow(Carbon::parse($now));
    }

    protected function tearDownBankTransfers(): void
    {
        Carbon::setTestNow();
    }

    protected function memberUser(): User
    {
        $member = User::factory()->member()->create([
            'savings_cycle_id' => SavingsCycle::forYear(2026)?->id,
        ]);
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    protected function staffUser(string $role): User
    {
        $user = User::factory()->staff()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function authed(User $user): static
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('test-token', ['*'])->plainTextToken);
    }

    /**
     * @return array<string, mixed> the transfer as returned by the API
     */
    protected function startTransfer(User $member, string $amount = '5000'): array
    {
        return $this->authed($member)
            ->postJson(self::TRANSFERS, ['amount' => $amount])
            ->assertCreated()
            ->json('data');
    }

    /**
     * Puts the member "in sync" the way a first January payment does, with
     * $net saved into January.
     */
    protected function memberWithJanuarySavings(string $net = '5000'): User
    {
        $member = $this->memberUser();

        $month = SavingsMonth::query()->create([
            'member_id' => $member->getKey(),
            'year' => 2026,
            'month' => 1,
            'status' => SavingsMonthStatus::OPEN,
        ]);

        SavingsContribution::query()->create([
            'member_id' => $member->getKey(),
            'savings_month_id' => $month->getKey(),
            'reference' => 'IWH-SAV-SEED-'.Str::upper(Str::random(4)),
            'amount' => bcadd($net, '100', 2),
            'platform_charge' => '100.00',
            'net_amount' => $net,
            'channel' => 'paystack',
            'status' => SavingsContributionStatus::CONFIRMED,
            'confirmed_at' => Carbon::parse('2026-01-10 09:00:00'),
        ]);

        return $member;
    }
}
