<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\PayoutBankAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalRequest;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class WithdrawalRequestTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST = '/api/v1/wallet/withdraw';

    private const LIST = '/api/v1/wallet/withdrawals';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Mail::fake();
    }

    private function member(string $balance = '50000.00', bool $withBankAccount = true): User
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);
        Wallet::create(['member_id' => $member->id, 'balance' => $balance]);

        if ($withBankAccount) {
            PayoutBankAccount::factory()->create(['user_id' => $member->id]);
        }

        return $member;
    }

    private function balance(User $member): string
    {
        return (string) Wallet::where('member_id', $member->id)->firstOrFail()->balance;
    }

    public function test_guests_and_accounts_without_permission_are_refused(): void
    {
        $this->postJson(self::REQUEST, ['amount' => 5000])->assertUnauthorized();
        $this->getJson(self::LIST)->assertUnauthorized();
        $cancel = self::LIST.'/'.Str::uuid().'/cancel';
        $this->postJson($cancel)->assertUnauthorized();

        $staff = User::factory()->staff()->create();
        $staff->assignRole(Roles::SUPPORT);

        $this->actingAs($staff)->postJson(self::REQUEST, ['amount' => 5000])->assertForbidden();
        $this->actingAs($staff)->getJson(self::LIST)->assertForbidden();

        $member = $this->member();
        $id = $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000])->json('data.id');
        $this->actingAs($staff)->postJson(self::LIST."/{$id}/cancel")->assertForbidden();
    }

    public function test_a_request_holds_the_money_and_pays_only_the_saved_account(): void
    {
        $member = $this->member();

        $response = $this->actingAs($member)
            ->postJson(self::REQUEST, [
                'amount' => '20000.50',
                // Anything about a destination is ignored
                'account_number' => '9999999999',
                'bank_code' => '999',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.amount', '20000.50')
            ->assertJsonPath('data.destination.account_number_masked', '******6789');

        $withdrawal = WithdrawalRequest::sole();
        $this->assertTrue(Str::isUuid($response->json('data.id')));
        $this->assertSame('0123456789', $withdrawal->account_number);
        $this->assertSame('058', $withdrawal->bank_code);
        $this->assertSame('29999.50', $this->balance($member));

        $entry = $withdrawal->walletTransaction;
        $this->assertSame(WalletTransactionType::WITHDRAWAL, $entry->type);
        $this->assertSame(WalletTransactionStatus::PENDING, $entry->status);
        $this->assertSame('50000.00', $entry->balance_before);
        $this->assertSame('29999.50', $entry->balance_after);

        $this->actingAs($member)->getJson('/api/v1/wallet')
            ->assertJsonPath('data.balance', '29999.50')
            ->assertJsonPath('data.pending_withdrawals', '20000.50');
    }

    public function test_bad_amounts_change_nothing(): void
    {
        $member = $this->member();

        foreach (['999.99', '0', '-5000', '5000.001', '1e4', 'abc'] as $amount) {
            $this->actingAs($member)->postJson(self::REQUEST, ['amount' => $amount])
                ->assertStatus(422)
                ->assertJsonValidationErrors('amount');
        }

        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => '50000.01'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'insufficient_wallet_balance');

        $this->assertSame('50000.00', $this->balance($member));
        $this->assertDatabaseCount('withdrawal_requests', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_only_one_withdrawal_can_be_open_at_a_time(): void
    {
        $member = $this->member();

        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000])->assertCreated();
        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000])
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'withdrawal_already_open');

        $this->assertSame('45000.00', $this->balance($member));
        $this->assertDatabaseCount('withdrawal_requests', 1);
    }

    public function test_a_repeated_idempotency_key_returns_the_same_request(): void
    {
        $member = $this->member();
        $headers = ['Idempotency-Key' => 'abc-123'];

        $first = $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000], $headers)->assertCreated();

        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000], $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 6000], $headers)
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'idempotency_key_reused');

        $this->assertSame('45000.00', $this->balance($member));
    }

    public function test_a_bank_account_is_required(): void
    {
        $this->actingAs($this->member(withBankAccount: false))
            ->postJson(self::REQUEST, ['amount' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'payout_account_required');
    }

    public function test_a_password_change_pauses_withdrawals_for_a_while(): void
    {
        $member = $this->member();

        $this->actingAs($member)->putJson('/api/v1/profile/password', [
            'current_password' => 'Password123',
            'password' => 'N3w-Passw0rd!42',
            'password_confirmation' => 'N3w-Passw0rd!42',
        ])->assertOk();

        $this->actingAs($member->fresh())->postJson(self::REQUEST, ['amount' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'security_hold');

        $this->travel(49)->hours();

        $this->actingAs($member->fresh())->postJson(self::REQUEST, ['amount' => 5000])->assertCreated();
    }

    public function test_cancelling_refunds_once_and_only_the_owner_can_do_it(): void
    {
        $member = $this->member();
        $id = $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000])->json('data.id');
        $cancel = self::LIST."/{$id}/cancel";

        $this->actingAs($this->member())->postJson($cancel)->assertNotFound();

        $this->actingAs($member)->postJson($cancel)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($member)->postJson($cancel)->assertStatus(422);

        $this->assertSame('50000.00', $this->balance($member));
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'reversal', 'status' => 'completed']);

        // A new request is possible once the previous one is closed
        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000])->assertCreated();
    }

    public function test_history_is_paginated_filterable_and_private(): void
    {
        $member = $this->member();
        $id = $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 5000])->json('data.id');
        $this->actingAs($member)->postJson(self::LIST."/{$id}/cancel")->assertOk();
        $this->actingAs($member)->postJson(self::REQUEST, ['amount' => 7000])->assertCreated();

        $other = $this->member();
        $this->actingAs($other)->postJson(self::REQUEST, ['amount' => 9000])->assertCreated();

        $this->actingAs($member)->getJson(self::LIST.'?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);
        $this->actingAs($member)->getJson(self::LIST.'?status=cancelled')->assertJsonPath('meta.total', 1);
        $this->actingAs($member)->getJson(self::LIST.'?search=7000')->assertJsonPath('meta.total', 1);
        $this->actingAs($member)->getJson(self::LIST.'?status=nope')->assertStatus(422);
    }
}
