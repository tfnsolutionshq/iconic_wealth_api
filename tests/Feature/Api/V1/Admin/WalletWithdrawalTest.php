<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\WalletTransactionStatus;
use App\Enums\WithdrawalStatus;
use App\Mail\SystemNotificationMail;
use App\Models\PayoutBankAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WalletWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/wallet-withdrawals';

    private const SECRET = 'sk_test_secret';

    /** Paystack's side of the story, changed by each test */
    private int $gatewayBalance = 100000000;

    /** accepted | refused | timeout */
    private string $transferBehaviour = 'accepted';

    /** @var array<string, mixed>|null  what GET transfer/verify knows; null = no such transfer */
    private ?array $transfer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Mail::fake();
        Http::preventStrayRequests();
        config(['services.paystack.secret_key' => self::SECRET]);

        Http::fake([
            'api.paystack.co/balance' => fn () => Http::response([
                'status' => true,
                'data' => [['currency' => 'NGN', 'balance' => $this->gatewayBalance]],
            ]),
            'api.paystack.co/transferrecipient' => Http::response([
                'status' => true,
                'data' => ['recipient_code' => 'RCP_test'],
            ], 201),
            'api.paystack.co/transfer/verify/*' => fn () => $this->transfer === null
                ? Http::response(['status' => false, 'message' => 'Transfer not found'], 404)
                : Http::response(['status' => true, 'data' => $this->transfer]),
            'api.paystack.co/transfer' => fn () => match ($this->transferBehaviour) {
                'timeout' => throw new ConnectionException('timed out'),
                'refused' => Http::response(['status' => false, 'message' => 'Transfers are disabled'], 400),
                default => Http::response(['status' => true, 'data' => ['status' => 'pending', 'transfer_code' => 'TRF_test']]),
            },
        ]);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->staff()->create();
        $user->assignRole($role);

        return $user;
    }

    private function withdrawal(string $firstName = 'Fatima', string $amount = '20000'): WithdrawalRequest
    {
        $member = User::factory()->member()->create(['first_name' => $firstName, 'last_name' => 'Saver']);
        $member->assignRole(Roles::MEMBER);
        Wallet::create(['member_id' => $member->id, 'balance' => '50000.00']);
        PayoutBankAccount::factory()->create([
            'user_id' => $member->id,
            'account_name' => strtoupper($firstName).' SAVER',
        ]);

        $id = $this->actingAs($member)
            ->postJson('/api/v1/wallet/withdraw', ['amount' => $amount])
            ->assertCreated()
            ->json('data.id');

        return WithdrawalRequest::findOrFail($id);
    }

    private function approved(?User $reviewer = null): WithdrawalRequest
    {
        $withdrawal = $this->withdrawal();

        $this->actingAs($reviewer ?? $this->staff(Roles::FINANCE))
            ->postJson(self::URL."/{$withdrawal->id}/approve")
            ->assertOk();

        return $withdrawal->fresh();
    }

    private function requestCode(User $releaser, WithdrawalRequest $withdrawal): string
    {
        $this->actingAs($releaser)
            ->postJson(self::URL."/{$withdrawal->id}/release-code", ['password' => 'Password123'])
            ->assertOk();

        $code = null;
        Mail::assertSent(SystemNotificationMail::class, function (SystemNotificationMail $mail) use ($releaser, &$code): bool {
            if (! $mail->hasTo($releaser->email) || ! isset($mail->details['Code'])) {
                return false;
            }

            $code = $mail->details['Code'];

            return true;
        });

        return (string) $code;
    }

    private function release(User $releaser, WithdrawalRequest $withdrawal, string $code): TestResponse
    {
        return $this->actingAs($releaser)->postJson(self::URL."/{$withdrawal->id}/release", ['code' => $code]);
    }

    /** Approved and released: the transfer is with Paystack. */
    private function released(): WithdrawalRequest
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);

        $this->release($releaser, $withdrawal, $this->requestCode($releaser, $withdrawal))->assertOk();

        return $withdrawal->fresh();
    }

    private function gatewaySays(WithdrawalRequest $withdrawal, string $status, ?int $kobo = null): void
    {
        $this->transfer = [
            'status' => $status,
            'reference' => $withdrawal->transfer_reference,
            'amount' => $kobo ?? 2000000,
            'currency' => 'NGN',
            'transfer_code' => 'TRF_test',
            'recipient' => ['details' => ['account_number' => '0123456789']],
        ];
    }

    private function webhook(WithdrawalRequest $withdrawal, string $event): TestResponse
    {
        $payload = json_encode(['event' => $event, 'data' => ['reference' => $withdrawal->transfer_reference]]);

        return $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, self::SECRET),
        ], $payload);
    }

    private function balance(WithdrawalRequest $withdrawal): string
    {
        return (string) Wallet::where('member_id', $withdrawal->member_id)->firstOrFail()->balance;
    }

    private function transfersSent(): int
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === 'https://api.paystack.co/transfer')->count();
    }

    // ---- Access ----

    public function test_guests_cannot_reach_any_endpoint(): void
    {
        $withdrawal = $this->withdrawal();
        $this->app['auth']->forgetGuards();

        $this->getJson(self::URL)->assertUnauthorized();
        $this->getJson(self::URL."/{$withdrawal->id}")->assertUnauthorized();

        foreach (['approve', 'reject', 'release-code', 'release', 'verify'] as $action) {
            $this->postJson(self::URL."/{$withdrawal->id}/{$action}")->assertUnauthorized();
        }
    }

    public function test_staff_without_permission_cannot_view_or_act(): void
    {
        $withdrawal = $this->withdrawal();
        $support = $this->staff(Roles::SUPPORT);

        $this->actingAs($support)->getJson(self::URL)->assertForbidden();
        $this->actingAs($support)->getJson(self::URL."/{$withdrawal->id}")->assertForbidden();

        foreach (['approve', 'reject', 'verify'] as $action) {
            $this->actingAs($support)->postJson(self::URL."/{$withdrawal->id}/{$action}")->assertForbidden();
        }
    }

    public function test_only_a_super_admin_can_release_even_if_the_permission_is_granted_elsewhere(): void
    {
        $withdrawal = $this->approved();
        Role::findByName(Roles::FINANCE, 'web')->givePermissionTo(Permissions::WALLET_RELEASE_WITHDRAWALS);

        foreach ([Roles::FINANCE, Roles::ADMIN] as $role) {
            $staff = $this->staff($role);
            $this->actingAs($staff)
                ->postJson(self::URL."/{$withdrawal->id}/release-code", ['password' => 'Password123'])
                ->assertForbidden();
            $this->release($staff, $withdrawal, '123456')->assertForbidden();
        }

        $this->assertSame(0, $this->transfersSent());
    }

    // ---- Listing ----

    public function test_list_shows_the_destination_captured_with_the_request(): void
    {
        $withdrawal = $this->withdrawal();

        $this->actingAs($this->staff(Roles::FINANCE))
            ->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('data.0.id', $withdrawal->id)
            ->assertJsonPath('data.0.member.name', 'Fatima Saver')
            ->assertJsonPath('data.0.bank_account.account_number', '0123456789')
            ->assertJsonPath('data.0.name_matches', true)
            ->assertJsonPath('data.0.amount', '20000.00')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_list_can_be_searched_filtered_and_validated(): void
    {
        $this->withdrawal('Fatima');
        $this->withdrawal('Ngozi');
        $finance = $this->staff(Roles::FINANCE);

        $this->actingAs($finance)->getJson(self::URL.'?search=Ngozi')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($finance)->getJson(self::URL.'?status=paid')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($finance)->getJson(self::URL.'?needs_attention=1')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($finance)->getJson(self::URL.'?status=all&per_page=1')->assertOk()->assertJsonPath('meta.last_page', 2);
        $this->actingAs($finance)->getJson(self::URL.'?status=unknown')->assertStatus(422);
        $this->actingAs($finance)->getJson(self::URL.'?per_page=500')->assertStatus(422);
    }

    public function test_rejected_requests_stay_in_the_list_and_can_be_filtered(): void
    {
        $rejected = $this->approved();
        $open = $this->withdrawal('Ngozi');
        $finance = $this->staff(Roles::FINANCE);

        $this->actingAs($finance)->postJson(self::URL."/{$rejected->id}/reject", ['reason' => 'No'])->assertOk();

        // The default view shows everything, newest first
        $this->actingAs($finance)->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.counts.all', 2)
            ->assertJsonPath('meta.counts.open', 1)
            ->assertJsonPath('meta.counts.requested', 1)
            ->assertJsonPath('meta.counts.rejected', 1)
            ->assertJsonPath('meta.counts.paid', 0)
            ->assertJsonPath('meta.amounts.paid', '0.00')
            ->assertJsonPath('meta.amounts.rejected', bcadd((string) $rejected->amount, '0', 2))
            ->assertJsonPath('meta.amounts.open', bcadd((string) $open->amount, '0', 2))
            ->assertJsonPath('meta.amounts.all', bcadd((string) $rejected->amount, (string) $open->amount, 2));

        $this->actingAs($finance)->getJson(self::URL.'?status=rejected')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $rejected->id)
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.rejection_reason', 'No');

        // The queue of work still excludes it
        $this->actingAs($finance)->getJson(self::URL.'?status=open')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $open->id);

        // Counts follow the search, but not the status being viewed
        $this->actingAs($finance)->getJson(self::URL.'?status=rejected&search=Ngozi')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.counts.all', 1)
            ->assertJsonPath('meta.counts.rejected', 0);
    }

    // ---- Review ----

    public function test_approval_moves_no_money_and_happens_once(): void
    {
        $withdrawal = $this->approved();

        $this->assertSame(WithdrawalStatus::APPROVED, $withdrawal->status);
        $this->assertSame('30000.00', $this->balance($withdrawal));
        $this->actingAs($this->staff(Roles::FINANCE))
            ->postJson(self::URL."/{$withdrawal->id}/approve")
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_rejection_refunds_exactly_once(): void
    {
        $withdrawal = $this->approved();
        $finance = $this->staff(Roles::FINANCE);

        $this->actingAs($finance)
            ->postJson(self::URL."/{$withdrawal->id}/reject", ['reason' => 'Name does not match'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->actingAs($finance)->postJson(self::URL."/{$withdrawal->id}/reject")->assertStatus(422);

        $this->assertSame('50000.00', $this->balance($withdrawal));
        $this->assertSame(1, WalletTransaction::where('type', 'reversal')->count());
        $this->artisan('wallet:audit');
    }

    // ---- Release ----

    public function test_release_sends_the_money_and_a_webhook_marks_it_paid(): void
    {
        $withdrawal = $this->released();

        $this->assertSame(WithdrawalStatus::PROCESSING, $withdrawal->status);
        $this->assertMatchesRegularExpression('/^iwh-wd-[0-9a-f]{32}$/', $withdrawal->transfer_reference);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/transferrecipient')
            && $r['account_number'] === '0123456789' && $r['bank_code'] === '058');
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.paystack.co/transfer'
            && $r['amount'] === 2000000 && $r['reference'] === $withdrawal->transfer_reference && $r['recipient'] === 'RCP_test');

        $this->gatewaySays($withdrawal, 'success');
        $this->webhook($withdrawal, 'transfer.success')->assertOk();
        $this->webhook($withdrawal, 'transfer.success')->assertOk();

        $withdrawal->refresh();
        $this->assertSame(WithdrawalStatus::PAID, $withdrawal->status);
        $this->assertSame(WalletTransactionStatus::COMPLETED, $withdrawal->walletTransaction->status);
        $this->assertSame('30000.00', $this->balance($withdrawal));
        $this->assertNull($withdrawal->open_member_id);
    }

    public function test_a_second_release_sends_nothing(): void
    {
        $withdrawal = $this->released();

        $this->release($this->staff(Roles::SUPER_ADMIN), $withdrawal, '123456')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_withdrawal_status');
        $this->actingAs($this->staff(Roles::FINANCE))->postJson(self::URL."/{$withdrawal->id}/reject")->assertStatus(422);

        $this->assertSame(1, $this->transfersSent());
        $this->assertSame('30000.00', $this->balance($withdrawal));
    }

    public function test_a_super_admin_who_approved_can_also_release(): void
    {
        $superAdmin = $this->staff(Roles::SUPER_ADMIN);
        $withdrawal = $this->approved($superAdmin);

        // Still two steps: the code is needed even for the same person
        $this->release($superAdmin, $withdrawal, '123456')->assertStatus(422);
        $this->release($superAdmin, $withdrawal, $this->requestCode($superAdmin, $withdrawal))->assertOk();

        $this->assertSame(1, $this->transfersSent());
        $this->assertSame($superAdmin->id, $withdrawal->fresh()->released_by_id);
    }

    public function test_another_code_cannot_be_requested_straight_away(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $this->requestCode($releaser, $withdrawal);

        $this->actingAs($releaser)
            ->postJson(self::URL."/{$withdrawal->id}/release-code", ['password' => 'Password123'])
            ->assertStatus(429)
            ->assertJsonPath('errors.code.0', 'code_cooldown');
    }

    public function test_a_code_needs_the_right_password(): void
    {
        $withdrawal = $this->approved();

        $this->actingAs($this->staff(Roles::SUPER_ADMIN))
            ->postJson(self::URL."/{$withdrawal->id}/release-code", ['password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'wrong_password');

        $this->assertNull($withdrawal->fresh()->release_code_hash);
    }

    public function test_wrong_codes_are_counted_and_then_the_code_dies(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $withdrawal);
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 4) as $attempt) {
            $this->release($releaser, $withdrawal, $wrong)->assertStatus(422);
            $this->assertSame($attempt, $withdrawal->fresh()->release_code_attempts);
        }

        $this->release($releaser, $withdrawal, $wrong)->assertStatus(429);
        $this->release($releaser, $withdrawal, $code)->assertStatus(422);

        $this->assertSame(0, $this->transfersSent());
    }

    public function test_a_code_expires_and_belongs_to_one_person_and_one_withdrawal(): void
    {
        $first = $this->approved();
        $second = $this->withdrawal('Ngozi');
        $this->actingAs($this->staff(Roles::FINANCE))->postJson(self::URL."/{$second->id}/approve")->assertOk();

        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $first);

        $this->release($releaser, $second, $code)->assertStatus(422)->assertJsonPath('errors.code.0', 'invalid_release_code');
        $this->release($this->staff(Roles::SUPER_ADMIN), $first, $code)->assertStatus(422);

        $this->travel(11)->minutes();
        $this->release($releaser, $first, $code)->assertStatus(422)->assertJsonPath('errors.code.0', 'expired_release_code');

        $this->assertSame(0, $this->transfersSent());
    }

    public function test_release_is_blocked_when_the_bank_details_changed(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $withdrawal);

        PayoutBankAccount::where('user_id', $withdrawal->member_id)->update(['account_number' => '9999999999']);

        $this->release($releaser, $withdrawal, $code)->assertStatus(422)->assertJsonPath('errors.code.0', 'destination_changed');
        $this->assertSame(0, $this->transfersSent());
    }

    public function test_whoever_typed_in_the_bank_details_cannot_release_to_them(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        PayoutBankAccount::where('user_id', $withdrawal->member_id)->update(['set_by_id' => $releaser->id]);

        $this->actingAs($releaser)
            ->postJson(self::URL."/{$withdrawal->id}/release-code", ['password' => 'Password123'])
            ->assertForbidden();
    }

    public function test_holds_and_suspension_block_release(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $withdrawal);

        $withdrawal->member->markSecurityChange();
        $this->release($releaser, $withdrawal, $code)->assertStatus(422)->assertJsonPath('errors.code.0', 'security_hold');

        $withdrawal->member->forceFill(['security_changed_at' => null, 'status' => 'suspended'])->save();
        $this->release($releaser, $withdrawal, $code)->assertStatus(422)->assertJsonPath('errors.code.0', 'member_not_active');

        $withdrawal->member->forceFill(['status' => 'active'])->save();
        $releaser->markSecurityChange();
        $this->release($releaser, $withdrawal, $code)->assertForbidden()->assertJsonPath('errors.code.0', 'releaser_security_hold');

        $this->assertSame(0, $this->transfersSent());
    }

    public function test_a_low_paystack_balance_does_not_spend_the_code(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $withdrawal);

        $this->gatewayBalance = 100;
        $this->release($releaser, $withdrawal, $code)->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'insufficient_gateway_balance');

        $this->gatewayBalance = 100000000;
        $this->release($releaser, $withdrawal, $code)->assertOk();
    }

    // ---- Unclear and failed transfers ----

    public function test_a_refused_transfer_returns_for_release_and_keeps_the_money_held(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $withdrawal);
        $this->transferBehaviour = 'refused';

        $this->release($releaser, $withdrawal, $code)->assertStatus(422)->assertJsonPath('errors.code.0', 'transfer_refused');

        $this->assertSame(WithdrawalStatus::APPROVED, $withdrawal->fresh()->status);
        $this->assertSame('30000.00', $this->balance($withdrawal));
    }

    public function test_a_timeout_never_refunds_until_paystack_has_no_record(): void
    {
        $this->transferBehaviour = 'timeout';
        $withdrawal = $this->released();

        $this->assertSame(WithdrawalStatus::PROCESSING, $withdrawal->status);

        $this->artisan('withdrawals:reconcile')->assertSuccessful();
        $this->assertSame(WithdrawalStatus::PROCESSING, $withdrawal->fresh()->status);

        $this->travel(31)->minutes();
        $this->artisan('withdrawals:reconcile')->assertSuccessful();

        $this->assertSame(WithdrawalStatus::APPROVED, $withdrawal->fresh()->status);
        $this->assertSame('30000.00', $this->balance($withdrawal));
    }

    public function test_a_timed_out_transfer_that_did_arrive_is_marked_paid(): void
    {
        $this->transferBehaviour = 'timeout';
        $withdrawal = $this->released();
        $this->gatewaySays($withdrawal, 'success');

        $this->actingAs($this->staff(Roles::FINANCE))
            ->postJson(self::URL."/{$withdrawal->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
    }

    public function test_a_failed_transfer_is_refunded_once(): void
    {
        $withdrawal = $this->released();
        $this->gatewaySays($withdrawal, 'failed');

        $this->webhook($withdrawal, 'transfer.failed')->assertOk();
        $this->webhook($withdrawal, 'transfer.failed')->assertOk();

        $this->assertSame(WithdrawalStatus::FAILED, $withdrawal->fresh()->status);
        $this->assertSame('50000.00', $this->balance($withdrawal));
        $this->assertSame(1, WalletTransaction::where('type', 'reversal')->count());
    }

    public function test_a_reversal_after_payment_is_refunded(): void
    {
        $withdrawal = $this->released();
        $this->gatewaySays($withdrawal, 'success');
        $this->webhook($withdrawal, 'transfer.success')->assertOk();

        $this->gatewaySays($withdrawal, 'reversed');
        $this->webhook($withdrawal, 'transfer.reversed')->assertOk();

        $this->assertSame(WithdrawalStatus::REVERSED, $withdrawal->fresh()->status);
        $this->assertSame('50000.00', $this->balance($withdrawal));
    }

    public function test_the_webhook_body_is_not_trusted(): void
    {
        $withdrawal = $this->released();
        $this->gatewaySays($withdrawal, 'pending');

        // The event claims success, but Paystack itself says otherwise
        $this->webhook($withdrawal, 'transfer.success')->assertOk();

        $this->assertSame(WithdrawalStatus::PROCESSING, $withdrawal->fresh()->status);
    }

    public function test_a_mismatched_transfer_is_flagged_without_moving_money(): void
    {
        $withdrawal = $this->released();
        $this->gatewaySays($withdrawal, 'success', kobo: 9900000);

        $this->webhook($withdrawal, 'transfer.success')->assertOk();

        $withdrawal->refresh();
        $this->assertTrue($withdrawal->needs_attention);
        $this->assertSame(WithdrawalStatus::PROCESSING, $withdrawal->status);
        $this->assertSame('30000.00', $this->balance($withdrawal));
    }

    public function test_a_request_cannot_be_refunded_while_paystack_holds_its_transfer(): void
    {
        $withdrawal = $this->approved();
        $releaser = $this->staff(Roles::SUPER_ADMIN);
        $code = $this->requestCode($releaser, $withdrawal);
        $this->transferBehaviour = 'refused';
        $this->release($releaser, $withdrawal, $code)->assertStatus(422);

        // It turns out the transfer was accepted after all
        $this->gatewaySays($withdrawal->fresh(), 'success');

        $this->actingAs($this->staff(Roles::FINANCE))
            ->postJson(self::URL."/{$withdrawal->id}/reject")
            ->assertStatus(409);

        $this->assertSame(WithdrawalStatus::PAID, $withdrawal->fresh()->status);
        $this->assertSame('30000.00', $this->balance($withdrawal));
    }
}
