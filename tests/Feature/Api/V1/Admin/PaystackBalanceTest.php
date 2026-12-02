<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaystackBalanceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/paystack/balance';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Http::preventStrayRequests();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->staff()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_guests_and_staff_without_permission_are_refused(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $this->actingAs($this->staff(Roles::SUPPORT))->getJson(self::URL)->assertForbidden();

        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);
        $this->actingAs($member)->getJson(self::URL)->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_withdrawal_staff_see_the_naira_balance(): void
    {
        Http::fake([
            'api.paystack.co/balance' => Http::response([
                'status' => true,
                'data' => [
                    ['currency' => 'GHS', 'balance' => 5000],
                    ['currency' => 'NGN', 'balance' => 613789379],
                ],
            ]),
        ]);

        foreach ([Roles::FINANCE, Roles::ADMIN, Roles::SUPER_ADMIN] as $role) {
            $this->actingAs($this->staff($role))
                ->getJson(self::URL)
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.currency', 'NGN')
                ->assertJsonPath('data.balance', '6137893.79')
                ->assertJsonPath('data.balance_kobo', 613789379);
        }
    }

    public function test_a_balance_of_zero_is_reported_when_there_is_no_naira_balance(): void
    {
        Http::fake(['api.paystack.co/balance' => Http::response(['status' => true, 'data' => []])]);

        $this->actingAs($this->staff(Roles::FINANCE))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.balance', '0.00');
    }

    public function test_a_paystack_failure_is_reported_cleanly(): void
    {
        Http::fake(['api.paystack.co/balance' => fn () => throw new ConnectionException('timed out')]);

        $this->actingAs($this->staff(Roles::FINANCE))
            ->getJson(self::URL)
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code.0', 'payment_verification_failed');
    }
}
