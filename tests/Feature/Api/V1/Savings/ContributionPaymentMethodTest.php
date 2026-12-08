<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Models\BankTransferPayment;
use App\Models\InAppNotification;
use App\Models\PlatformSetting;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BankTransferTestHelpers;
use Tests\TestCase;

/**
 * One endpoint, POST /savings/contributions, takes both Paystack and bank
 * transfer payments; the follow-up steps hang off the contribution reference.
 */
class ContributionPaymentMethodTest extends TestCase
{
    use BankTransferTestHelpers;
    use RefreshDatabase;

    private const CONTRIBUTIONS = '/api/v1/savings/contributions';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBankTransfers();

        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->tearDownBankTransfers();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed> the data of the response to a bank transfer contribution
     */
    private function startBankTransfer(\App\Models\User $member, string $amount = '5000'): array
    {
        return $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => $amount, 'method' => 'bank_transfer'])
            ->assertCreated()
            ->json('data');
    }

    public function test_the_method_must_be_paystack_or_bank_transfer(): void
    {
        $this->authed($this->memberUser())
            ->postJson(self::CONTRIBUTIONS, ['amount' => '5000', 'method' => 'cheque'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('method');
    }

    public function test_choosing_bank_transfer_returns_the_code_and_the_company_account(): void
    {
        $member = $this->memberUser();

        $data = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => '5000', 'method' => 'bank_transfer'])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment.method', 'bank_transfer')
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.payment.authorization_url', null)
            ->assertJsonPath('data.payment.amount', '5100.00')
            ->assertJsonPath('data.payment.bank_account.bank_name', 'Access Bank')
            ->assertJsonPath('data.payment.bank_account.account_number', '0123456789')
            ->assertJsonPath('data.payment.bank_account.account_name', 'Iconic Wealth Hub')
            ->assertJsonPath('data.contribution.status', 'pending')
            ->assertJsonPath('data.contribution.net_amount', '5000.00')
            ->assertJsonPath('data.contribution.platform_charge', '100.00')
            ->json('data');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{5}$/', $data['payment']['narration_code']);
        $this->assertTrue(Str::isUuid($data['contribution']['id']));
        $this->assertSame($data['contribution']['reference'], $data['payment']['reference']);
        $this->assertDatabaseHas('bank_transfer_payments', [
            'narration_code' => $data['payment']['narration_code'],
            'member_id' => $member->id,
            'status' => 'pending',
        ]);
    }

    public function test_the_platform_charge_follows_the_same_rule_for_both_methods(): void
    {
        \App\Models\SavingsCycle::forYear(2026)?->update(['platform_charge_per_payment' => '0.00']);

        $data = $this->startBankTransfer($this->memberUser(), '5000');

        $this->assertSame('5000.00', $data['payment']['amount']);
        $this->assertSame('0.00', $data['contribution']['platform_charge']);
    }

    public function test_paystack_is_still_the_default_and_now_says_so(): void
    {
        config(['services.paystack.secret_key' => 'sk_test_x']);
        Http::fake([
            'api.paystack.co/transaction/initialize' => fn ($request) => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/x',
                    'access_code' => 'ac_x',
                    'reference' => (string) ($request->data()['reference'] ?? 'x'),
                ],
            ], 200),
        ]);
        $member = $this->memberUser();

        foreach ([[], ['method' => 'paystack']] as $extra) {
            $this->authed($member)
                ->postJson(self::CONTRIBUTIONS, ['amount' => '5000'] + $extra)
                ->assertCreated()
                ->assertJsonPath('data.payment.method', 'paystack')
                ->assertJsonPath('data.payment.authorization_url', 'https://checkout.paystack.com/x');
        }

        $this->assertDatabaseCount('bank_transfer_payments', 0);
    }

    public function test_a_bank_transfer_needs_the_company_account_to_be_set(): void
    {
        PlatformSetting::query()->where('key', 'company_bank_account')->delete();

        $this->authed($this->memberUser())
            ->postJson(self::CONTRIBUTIONS, ['amount' => '5000', 'method' => 'bank_transfer'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'bank_transfer_unavailable');
    }

    public function test_the_whole_journey_runs_through_the_contributions_endpoints(): void
    {
        $member = $this->memberUser();
        $admin = $this->staffUser(Roles::ADMIN);
        $data = $this->startBankTransfer($member, '5000');
        $reference = $data['payment']['reference'];

        // Not in the member's history, and not visible to the admin, until the member confirms
        $this->authed($member)->getJson(self::CONTRIBUTIONS)->assertOk()->assertJsonPath('meta.total', 0);
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS)->assertOk()->assertJsonPath('meta.total', 0);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')
            ->assertOk()
            ->assertJsonPath('data.contribution.reference', $reference)
            ->assertJsonPath('data.contribution.status', 'pending')
            ->assertJsonPath('data.contribution.bank_transfer.status', 'awaiting_approval');

        // Now it is in the history, and the admin has it waiting for approval
        $this->authed($member)->getJson(self::CONTRIBUTIONS)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.bank_transfer.narration_code', $data['payment']['narration_code']);

        $listed = $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=awaiting_approval&search='.$data['payment']['narration_code'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->assertTrue(InAppNotification::query()->where('user_id', $admin->id)->where('event', 'bank_transfer_awaiting_approval')->exists());

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$listed->json('data.0.id').'/approve')->assertOk();

        $this->authed($member)->getJson(self::CONTRIBUTIONS)
            ->assertOk()
            ->assertJsonPath('data.0.status', 'confirmed')
            ->assertJsonPath('data.0.bank_transfer.status', 'paid');
        $this->assertSame('5000.00', $member->savingsMonths()->where('month', 1)->firstOrFail()->savedAmount());
    }

    public function test_marking_paid_twice_is_harmless(): void
    {
        $member = $this->memberUser();
        $this->staffUser(Roles::ADMIN);
        $reference = $this->startBankTransfer($member)['payment']['reference'];

        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')->assertOk();
        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')
            ->assertOk()
            ->assertJsonPath('data.contribution.bank_transfer.status', 'awaiting_approval');

        $this->assertSame(1, InAppNotification::query()->where('event', 'bank_transfer_awaiting_approval')->count());
    }

    public function test_a_member_can_cancel_a_transfer_before_confirming_it(): void
    {
        $member = $this->memberUser();
        $reference = $this->startBankTransfer($member)['payment']['reference'];

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$reference.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.contribution.status', 'failed')
            ->assertJsonPath('data.contribution.bank_transfer.status', 'cancelled');

        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')->assertStatus(422);
        $this->authed($member)->getJson(self::CONTRIBUTIONS)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_a_confirmed_transfer_can_no_longer_be_cancelled(): void
    {
        $member = $this->memberUser();
        $this->staffUser(Roles::ADMIN);
        $reference = $this->startBankTransfer($member)['payment']['reference'];
        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')->assertOk();

        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/cancel')->assertStatus(422);
    }

    public function test_starting_another_transfer_replaces_the_unconfirmed_one(): void
    {
        $member = $this->memberUser();
        $first = $this->startBankTransfer($member, '1000');
        $second = $this->startBankTransfer($member, '2000');

        $this->assertNotSame($first['payment']['narration_code'], $second['payment']['narration_code']);
        $this->assertSame(1, BankTransferPayment::query()->where('member_id', $member->id)->where('status', 'pending')->count());
        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/'.$first['payment']['reference'].'/paid')->assertStatus(422);
    }

    public function test_someone_elses_or_an_unknown_reference_is_not_found(): void
    {
        $owner = $this->memberUser();
        $reference = $this->startBankTransfer($owner)['payment']['reference'];
        $stranger = $this->memberUser();

        $this->authed($stranger)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')->assertNotFound();
        $this->authed($stranger)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/cancel')->assertNotFound();
        $this->authed($owner)->postJson(self::CONTRIBUTIONS.'/IWH-SAV-NOPE/paid')->assertNotFound();
        $this->authed($owner)->postJson(self::CONTRIBUTIONS.'/IWH-SAV-NOPE/cancel')->assertNotFound();
        $this->assertDatabaseHas('bank_transfer_payments', ['status' => 'pending']);
    }

    public function test_the_follow_up_endpoints_need_a_login_and_the_savings_permission(): void
    {
        $reference = $this->startBankTransfer($this->memberUser())['payment']['reference'];

        // Drop the login the setup above used, so these really are guests
        $this->flushHeaders();
        \Illuminate\Support\Facades\Auth::forgetGuards();

        $this->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')->assertUnauthorized();
        $this->postJson(self::CONTRIBUTIONS.'/'.$reference.'/cancel')->assertUnauthorized();

        $staff = $this->staffUser(Roles::SUPPORT);
        $this->authed($staff)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/paid')->assertForbidden();
        $this->authed($staff)->postJson(self::CONTRIBUTIONS.'/'.$reference.'/cancel')->assertForbidden();
        $this->authed($staff)->postJson(self::CONTRIBUTIONS, ['amount' => '5000', 'method' => 'bank_transfer'])->assertForbidden();
    }

    public function test_a_paystack_reference_has_no_bank_transfer_steps(): void
    {
        $member = $this->memberUser();
        $month = \App\Models\SavingsMonth::query()->create(['member_id' => $member->id, 'year' => 2026, 'month' => 1, 'status' => 'open']);
        \App\Models\SavingsContribution::query()->create([
            'member_id' => $member->id,
            'savings_month_id' => $month->id,
            'reference' => 'IWH-SAV-PAYSTACK-9',
            'amount' => '1100.00',
            'platform_charge' => '100.00',
            'net_amount' => '1000.00',
            'channel' => 'paystack',
            'status' => 'pending',
        ]);

        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/IWH-SAV-PAYSTACK-9/paid')->assertNotFound();
        $this->authed($member)->postJson(self::CONTRIBUTIONS.'/IWH-SAV-PAYSTACK-9/cancel')->assertNotFound();
        $this->assertDatabaseHas('savings_contributions', ['reference' => 'IWH-SAV-PAYSTACK-9', 'status' => 'pending']);
    }
}
