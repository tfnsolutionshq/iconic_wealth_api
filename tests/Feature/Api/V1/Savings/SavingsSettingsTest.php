<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Enums\SavingsRule;
use App\Models\SavingsSetting;
use App\Models\User;
use App\Services\SavingsSettings;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SavingsSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/savings/settings')->assertStatus(401);
    }

    public function test_authenticated_member_can_view_savings_settings(): void
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->getJson('/api/v1/savings/settings')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.minimum_per_payment.value', '10000.00')
            ->assertJsonPath('data.mid_year_joining_cutoff.value', 'September')
            ->assertJsonPath('data.payout_date.value', '2027-12-14')
            ->assertJsonPath('data.platform_charge_per_payment.value', '100.00');

        $this->assertCount(4, $response->json('data'));
    }

    public function test_settings_response_exposes_rule_metadata(): void
    {
        $staff = User::factory()->staff()->create();
        $staff->assignRole(Roles::SUPPORT);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($staff))
            ->getJson('/api/v1/savings/settings')
            ->assertOk()
            ->assertJsonPath('data.minimum_per_payment.label', 'Minimum per payment')
            ->assertJsonPath('data.minimum_per_payment.type', 'amount')
            ->assertJsonPath('data.mid_year_joining_cutoff.type', 'month')
            ->assertJsonPath('data.payout_date.type', 'date')
            ->assertJsonPath('data.platform_charge_per_payment.type', 'amount');
    }

    public function test_account_without_view_permission_is_forbidden(): void
    {
        $member = User::factory()->member()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->getJson('/api/v1/savings/settings')
            ->assertStatus(403);
    }

    public function test_minimum_per_payment_falls_back_to_env_config_when_not_set_by_admin(): void
    {
        SavingsSetting::query()->where('rule', SavingsRule::MINIMUM_PER_PAYMENT->value)->delete();

        config(['iconic.savings.default_minimum_amount' => '12500']);

        $this->assertSame('12500.00', app(SavingsSettings::class)->minimumPerPayment());

        config(['iconic.savings.default_minimum_amount' => '10000.00']);

        $this->assertSame('10000.00', app(SavingsSettings::class)->minimumPerPayment());

        // When admin sets a value in DB, it overrides the env fallback
        SavingsSetting::query()->create([
            'rule' => SavingsRule::MINIMUM_PER_PAYMENT->value,
            'value' => '25000.00',
        ]);

        $this->assertSame('25000.00', app(SavingsSettings::class)->minimumPerPayment());
    }
}
