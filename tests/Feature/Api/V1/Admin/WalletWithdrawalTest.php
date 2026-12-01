<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\PayoutBankAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/wallet-withdrawals';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->staff()->create();
        $user->assignRole($role);

        return $user;
    }

    private function withdrawal(string $firstName, bool $withBankAccount = true): WalletTransaction
    {
        $member = User::factory()->member()->create(['first_name' => $firstName, 'last_name' => 'Saver']);
        $wallet = Wallet::create(['member_id' => $member->id, 'balance' => '50000.00']);

        if ($withBankAccount) {
            PayoutBankAccount::create([
                'user_id' => $member->id,
                'bank_name' => 'Guaranty Trust Bank',
                'bank_code' => '058',
                'account_number' => '0123456789',
                'account_name' => strtoupper($firstName).' SAVER',
                'currency' => 'NGN',
                'is_active' => true,
                'verified_at' => now(),
            ]);
        }

        return WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'member_id' => $member->id,
            'reference' => 'IWH-WAL-TEST-'.strtoupper($firstName),
            'type' => WalletTransactionType::WITHDRAWAL,
            'amount' => '20000.00',
            'status' => WalletTransactionStatus::PENDING,
        ]);
    }

    public function test_guests_and_staff_without_permission_cannot_list_withdrawals(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->staff(Roles::SUPPORT))->getJson(self::URL)->assertForbidden();
    }

    public function test_list_shows_the_member_name_and_full_bank_details(): void
    {
        $this->withdrawal('Fatima');

        $this->actingAs($this->staff(Roles::FINANCE))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.0.member.name', 'Fatima Saver')
            ->assertJsonPath('data.0.bank_account.bank_name', 'Guaranty Trust Bank')
            ->assertJsonPath('data.0.bank_account.account_number', '0123456789')
            ->assertJsonPath('data.0.bank_account.account_name', 'FATIMA SAVER')
            ->assertJsonPath('data.0.amount', '20000.00')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_member_without_a_bank_account_shows_none(): void
    {
        $this->withdrawal('Ngozi', withBankAccount: false);

        $this->actingAs($this->staff(Roles::FINANCE))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.0.member.name', 'Ngozi Saver')
            ->assertJsonPath('data.0.bank_account', null);
    }

    public function test_list_can_be_searched_filtered_and_validated(): void
    {
        $this->withdrawal('Fatima');
        $this->withdrawal('Ngozi', withBankAccount: false);
        $finance = $this->staff(Roles::FINANCE);

        $this->actingAs($finance)->getJson(self::URL.'?search=Ngozi')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($finance)->getJson(self::URL.'?search=0123456789')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($finance)->getJson(self::URL.'?status=completed')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($finance)->getJson(self::URL.'?status=all&per_page=1')->assertOk()->assertJsonPath('meta.last_page', 2);
        $this->actingAs($finance)->getJson(self::URL.'?status=unknown')->assertStatus(422);
        $this->actingAs($finance)->getJson(self::URL.'?per_page=500')->assertStatus(422);
    }

    public function test_approval_response_includes_the_bank_details(): void
    {
        $withdrawal = $this->withdrawal('Fatima');

        $this->actingAs($this->staff(Roles::FINANCE))
            ->postJson(self::URL."/{$withdrawal->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.bank_account.account_number', '0123456789');
    }

    public function test_members_do_not_receive_bank_details_in_their_own_history(): void
    {
        $withdrawal = $this->withdrawal('Fatima');
        $member = $withdrawal->member;
        $member->assignRole(Roles::MEMBER);

        $this->actingAs($member)
            ->getJson('/api/v1/wallet/transactions')
            ->assertOk()
            ->assertJsonMissingPath('data.0.bank_account')
            ->assertJsonMissingPath('data.0.member');
    }
}
