<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WalletFundingSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $charge = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Mail::fake();
        Http::preventStrayRequests();
        config(['services.paystack.secret_key' => 'sk_test_secret']);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => fn () => Http::response(['status' => true, 'data' => $this->charge]),
        ]);
    }

    private function member(): User
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);
        Wallet::create(['member_id' => $member->id, 'balance' => '0.00']);

        return $member;
    }

    private function entry(User $member, WalletTransactionType $type, string $reference): WalletTransaction
    {
        return WalletTransaction::create([
            'wallet_id' => $member->wallet->id,
            'member_id' => $member->id,
            'reference' => $reference,
            'type' => $type,
            'amount' => '50000.00',
            'status' => WalletTransactionStatus::PENDING,
        ]);
    }

    private function paid(string $reference, int $kobo, string $currency = 'NGN'): void
    {
        $this->charge = ['status' => 'success', 'reference' => $reference, 'amount' => $kobo, 'currency' => $currency];
    }

    private function verify(User $member, string $reference): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($member)->postJson("/api/v1/wallet/fund/{$reference}/verify");
    }

    private function balance(User $member): string
    {
        return (string) Wallet::where('member_id', $member->id)->firstOrFail()->balance;
    }

    public function test_a_withdrawal_reference_cannot_be_verified_as_a_top_up(): void
    {
        $member = $this->member();
        $this->entry($member, WalletTransactionType::WITHDRAWAL, 'IWH-WAL-WITHDRAW');
        $this->paid('IWH-WAL-WITHDRAW', 5000000);

        $this->verify($member, 'IWH-WAL-WITHDRAW')->assertNotFound();

        $this->assertSame('0.00', $this->balance($member));
    }

    public function test_only_the_exact_naira_amount_credits_a_top_up(): void
    {
        $member = $this->member();
        $entry = $this->entry($member, WalletTransactionType::TOPUP, 'IWH-WAL-TOPUP');

        foreach ([[100, 'NGN'], [5000000, 'USD']] as [$kobo, $currency]) {
            $this->paid('IWH-WAL-TOPUP', $kobo, $currency);
            $this->verify($member, 'IWH-WAL-TOPUP')
                ->assertStatus(422)
                ->assertJsonPath('errors.code.0', 'wallet_funding_mismatch');
        }

        $this->assertSame('0.00', $this->balance($member));
        $this->assertDatabaseHas('audit_logs', ['action' => 'wallet.topup.mismatch']);

        $this->paid('IWH-WAL-TOPUP', 5000000);
        $this->verify($member, 'IWH-WAL-TOPUP')->assertOk();
        $this->verify($member, 'IWH-WAL-TOPUP')->assertOk();

        $this->assertSame('50000.00', $this->balance($member));
        $this->assertSame('50000.00', $entry->fresh()->balance_after);
        $this->artisan('wallet:audit')->assertSuccessful();
    }

    public function test_a_top_up_where_the_customer_also_pays_the_paystack_fee_is_credited_in_full(): void
    {
        $member = $this->member();
        $this->entry($member, WalletTransactionType::TOPUP, 'IWH-WAL-FEE');

        $this->charge = [
            'status' => 'success',
            'reference' => 'IWH-WAL-FEE',
            'currency' => 'NGN',
            'amount' => 5000000 + 100000,
            'requested_amount' => 5000000,
            'fees' => 100000,
        ];

        $this->verify($member, 'IWH-WAL-FEE')->assertOk();

        // The member gets what was asked for; the fee they paid is Paystack's
        $this->assertSame('50000.00', $this->balance($member));
    }

    public function test_a_webhook_with_the_wrong_amount_credits_nothing(): void
    {
        $member = $this->member();
        $this->entry($member, WalletTransactionType::TOPUP, 'IWH-WAL-HOOK');

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => ['reference' => 'IWH-WAL-HOOK', 'amount' => 100, 'currency' => 'NGN', 'status' => 'success'],
        ]);

        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, 'sk_test_secret'),
        ], $payload)->assertOk();

        $this->assertSame('0.00', $this->balance($member));
    }

    public function test_the_audit_command_reports_money_that_does_not_add_up(): void
    {
        $member = $this->member();
        $member->wallet->forceFill(['balance' => '100.00'])->save();

        $this->artisan('wallet:audit')->assertFailed();
    }

    public function test_funding_amounts_must_be_plain_two_decimal_numbers(): void
    {
        $member = $this->member();

        foreach (['100.009', '1e5'] as $amount) {
            $this->actingAs($member)->postJson('/api/v1/wallet/fund', ['amount' => $amount])
                ->assertStatus(422)
                ->assertJsonValidationErrors('amount');
        }
    }
}
