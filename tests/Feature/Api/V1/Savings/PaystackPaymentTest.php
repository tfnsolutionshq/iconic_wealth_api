<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Services\PaystackService;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaystackPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const TARGET = '/api/v1/savings/target';

    private const CONTRIBUTIONS = '/api/v1/savings/contributions';

    private const WEBHOOK = '/api/v1/webhooks/paystack';

    private const SECRET = 'sk_test_webhook_secret';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);

        SavingsCycle::query()->firstOrCreate(
            ['year' => 2026],
            [
                'minimum_per_payment'         => '10000.00',
                'platform_charge_per_payment' => '100.00',
                'mid_year_cutoff_month'       => 'September',
                'payout_date'                 => '2026-12-14',
            ]
        );

        config(['services.paystack.secret_key' => self::SECRET]);

        Carbon::setTestNow(Carbon::parse('2026-01-10 09:00:00'));

        $this->fakePaystack();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fakePaystack(array $overrides = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();

        Http::fake(array_merge([
            'api.paystack.co/transaction/initialize' => function (HttpRequest $request) {
                $payload = $request->data();
                $reference = (string) ($payload['reference'] ?? 'reference');

                return Http::response([
                    'status' => true,
                    'message' => 'Authorization URL created',
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/'.$reference,
                        'access_code' => 'ac_'.$reference,
                        'reference' => $reference,
                    ],
                ], 200);
            },
            'api.paystack.co/transaction/verify/*' => function (HttpRequest $request) {
                $reference = rawurldecode(Str::afterLast($request->url(), '/'));
                $contribution = SavingsContribution::query()->where('reference', $reference)->first();

                return Http::response([
                    'status' => true,
                    'message' => 'Verification successful',
                    'data' => [
                        'reference' => $reference,
                        'status' => 'success',
                        'currency' => 'NGN',
                        'amount' => $contribution === null
                            ? 0
                            : PaystackService::toSubunit((string) $contribution->amount),
                    ],
                ], 200);
            },
        ], $overrides));
    }

    private function member(): User
    {
        $cycle = SavingsCycle::forYear(2026);

        $member = User::factory()->member()->create([
            'savings_cycle_id' => $cycle?->id,
        ]);
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function authed(User $member): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$member->createToken('test-token', ['*'])->plainTextToken);
    }

    private function memberWithTarget(string $target = '15000'): User
    {
        $member = $this->member();

        $this->authed($member)
            ->postJson(self::TARGET, ['target_amount' => $target])
            ->assertOk();

        return $member;
    }

    private function pendingContribution(User $member, string $amount = '5000'): SavingsContribution
    {
        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => $amount])
            ->assertStatus(201);

        return SavingsContribution::query()
            ->where('reference', $response->json('data.contribution.reference'))
            ->firstOrFail();
    }

    private function postWebhook(array $payload, ?string $signature = null): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature ??= hash_hmac('sha512', $body, self::SECRET);

        return $this->call(
            'POST',
            self::WEBHOOK,
            [],
            [],
            [],
            $this->transformHeadersToServerVars([
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'x-paystack-signature' => $signature,
            ]),
            $body,
        );
    }

    // ---------------------------------------------------------------------
    // Initialization
    // ---------------------------------------------------------------------

    public function test_contribution_returns_paystack_checkout_details(): void
    {
        $member = $this->memberWithTarget('20000');

        $response = $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(201);

        $reference = $response->json('data.contribution.reference');

        $response
            ->assertJsonPath('data.contribution.status', 'pending')
            ->assertJsonPath('data.contribution.gateway_reference', $reference)
            ->assertJsonPath('data.payment.status', 'pending')
            ->assertJsonPath('data.payment.reference', $reference)
            ->assertJsonPath('data.payment.access_code', 'ac_'.$reference)
            ->assertJsonPath('data.payment.authorization_url', 'https://checkout.paystack.com/'.$reference);

        $this->assertDatabaseHas('savings_contributions', [
            'reference' => $reference,
            'status' => 'pending',
            'confirmed_at' => null,
        ]);
    }

    public function test_initialization_failure_returns_an_error(): void
    {
        $member = $this->memberWithTarget('20000');

        $this->fakePaystack([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => false,
                'message' => 'Invalid key',
            ], 401),
        ]);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code.0', 'payment_initialization_failed');

        $this->assertDatabaseCount('savings_contributions', 0);
    }

    // ---------------------------------------------------------------------
    // Verify endpoint
    // ---------------------------------------------------------------------

    public function test_verify_confirms_the_payment_and_credits_the_month(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk()
            ->assertJsonPath('data.contribution.status', 'confirmed')
            ->assertJsonPath('data.target_met', true)
            ->assertJsonPath('message', 'Payment confirmed. Your savings has been credited.');

        $contribution->refresh();

        $this->assertNotNull($contribution->confirmed_at);
        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'savings.contribution.confirmed',
        ]);
    }

    public function test_verify_is_idempotent(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk();

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk()
            ->assertJsonPath('data.contribution.status', 'confirmed');

        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
        $this->assertSame(1, $member->savingsContributions()->where('status', 'confirmed')->count());
    }

    public function test_verify_rejects_an_amount_mismatch(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->fakePaystack([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'reference' => $contribution->reference,
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 100,
                ],
            ], 200),
        ]);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'payment_amount_mismatch');

        $this->assertSame('pending', $contribution->fresh()->status->value);
        $this->assertSame('0.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_verify_marks_a_failed_transaction_as_failed(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->fakePaystack([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'reference' => $contribution->reference,
                    'status' => 'failed',
                    'amount' => PaystackService::toSubunit((string) $contribution->amount),
                ],
            ], 200),
        ]);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk()
            ->assertJsonPath('data.contribution.status', 'failed');

        $this->assertSame('0.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_verify_returns_not_found_for_an_unknown_reference(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/IWH-SAV-20260610-ZZZZ/verify')
            ->assertStatus(404)
            ->assertJsonPath('errors.code.0', 'savings_contribution_not_found');
    }

    public function test_a_member_cannot_verify_another_members_contribution(): void
    {
        $owner = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($owner, '15000');

        $other = $this->member();
        Auth::forgetGuards();

        $this->authed($other)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertStatus(404)
            ->assertJsonPath('errors.code.0', 'savings_contribution_not_found');
    }

    public function test_verify_requires_authentication(): void
    {
        $this->postJson(self::CONTRIBUTIONS.'/IWH-SAV-20260610-ABCD/verify')
            ->assertStatus(401);
    }

    // ---------------------------------------------------------------------
    // Webhook
    // ---------------------------------------------------------------------

    public function test_webhook_confirms_a_pending_contribution(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->postWebhook([
            'event' => 'charge.success',
            'data' => [
                'reference' => $contribution->reference,
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => PaystackService::toSubunit((string) $contribution->amount),
            ],
        ])->assertOk();

        $contribution->refresh();

        $this->assertSame('confirmed', $contribution->status->value);
        $this->assertNotNull($contribution->confirmed_at);
        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_a_payment_where_the_customer_also_pays_the_paystack_fee_is_confirmed(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');
        $asked = PaystackService::toSubunit((string) $contribution->amount);

        // The account makes the customer bear the fee, so the total charged is higher
        $charge = [
            'reference' => $contribution->reference,
            'status' => 'success',
            'currency' => 'NGN',
            'amount' => $asked + 162589,
            'requested_amount' => $asked,
            'fees' => 162589,
        ];

        $this->fakePaystack([
            'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => $charge], 200),
        ]);

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS.'/'.$contribution->reference.'/verify')
            ->assertOk();

        $this->assertSame('confirmed', $contribution->fresh()->status->value);
        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_a_payment_for_less_than_was_asked_is_never_confirmed(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $charge = [
            'reference' => $contribution->reference,
            'status' => 'success',
            'currency' => 'NGN',
            'amount' => 10000,
            'requested_amount' => 10000,
            'fees' => 0,
        ];

        // Over the webhook, which has no member signed in
        $this->postWebhook(['event' => 'charge.success', 'data' => $charge])->assertOk();
        $this->assertSame('pending', $contribution->fresh()->status->value);

        // Over the callback
        $this->fakePaystack([
            'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => $charge], 200),
        ]);
        config(['services.paystack.callback_url' => 'http://localhost:5173/member/contribute/result']);
        $this->get('/api/v1/payments/paystack/callback?reference='.$contribution->reference)->assertRedirect();
        $this->assertSame('pending', $contribution->fresh()->status->value);

        // A wrong currency is refused as well
        $this->postWebhook(['event' => 'charge.success', 'data' => [
            'reference' => $contribution->reference,
            'currency' => 'USD',
            'amount' => PaystackService::toSubunit((string) $contribution->amount),
        ]])->assertOk();
        $this->assertSame('pending', $contribution->fresh()->status->value);
    }

    public function test_webhook_is_idempotent(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => $contribution->reference,
                'status' => 'success',
                'currency' => 'NGN',
                'amount' => PaystackService::toSubunit((string) $contribution->amount),
            ],
        ];

        $this->postWebhook($payload)->assertOk();
        $this->postWebhook($payload)->assertOk();

        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
        $this->assertSame(1, $member->savingsContributions()->where('status', 'confirmed')->count());
    }

    public function test_webhook_rejects_an_invalid_signature(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->postWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => $contribution->reference],
        ], 'not-a-valid-signature')
            ->assertStatus(401)
            ->assertJsonPath('errors.code.0', 'invalid_webhook_signature');

        $this->assertSame('pending', $contribution->fresh()->status->value);
    }

    public function test_webhook_ignores_other_events_and_unknown_references(): void
    {
        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->postWebhook([
            'event' => 'transfer.success',
            'data' => ['reference' => $contribution->reference],
        ])->assertOk();

        $this->postWebhook([
            'event' => 'charge.success',
            'data' => ['reference' => 'IWH-SAV-20260610-UNKNOWN'],
        ])->assertOk();

        $this->assertSame('pending', $contribution->fresh()->status->value);
    }

    public function test_initialize_sends_backend_callback_url(): void
    {
        $member = $this->memberWithTarget('15000');

        $this->authed($member)
            ->postJson(self::CONTRIBUTIONS, ['amount' => 15000])
            ->assertStatus(201);

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_contains($request->url(), '/transaction/initialize')) {
                return false;
            }

            return $request->data()['callback_url'] === route('payments.paystack.callback');
        });
    }

    public function test_callback_verifies_and_confirms_pending_contribution_before_redirecting_to_frontend(): void
    {
        config(['services.paystack.callback_url' => 'http://localhost:5173/member/contribute/result']);

        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $response = $this->get('/api/v1/payments/paystack/callback?trxref='.$contribution->reference.'&reference='.$contribution->reference);

        $response->assertRedirect('http://localhost:5173/member/contribute/result?trxref='.$contribution->reference.'&reference='.$contribution->reference);

        $contribution->refresh();

        $this->assertSame('confirmed', $contribution->status->value);
        $this->assertNotNull($contribution->confirmed_at);
        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_callback_is_idempotent_when_contribution_already_confirmed(): void
    {
        config(['services.paystack.callback_url' => 'http://localhost:5173/member/contribute/result']);

        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $url = '/api/v1/payments/paystack/callback?trxref='.$contribution->reference.'&reference='.$contribution->reference;

        $this->get($url)->assertRedirect();
        $this->get($url)->assertRedirect();

        $this->assertSame('15000.00', $member->savingsMonths()->firstOrFail()->savedAmount());
        $this->assertSame(1, $member->savingsContributions()->where('status', 'confirmed')->count());
    }

    public function test_callback_marks_failed_transaction_as_failed_and_redirects(): void
    {
        config(['services.paystack.callback_url' => 'http://localhost:5173/member/contribute/result']);

        $this->fakePaystack([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'IWH-SAV-FAILED',
                    'status' => 'failed',
                    'amount' => 1510000,
                ],
            ], 200),
        ]);

        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->get('/api/v1/payments/paystack/callback?trxref='.$contribution->reference.'&reference='.$contribution->reference)
            ->assertRedirect('http://localhost:5173/member/contribute/result?trxref='.$contribution->reference.'&reference='.$contribution->reference);

        $this->assertSame('failed', $contribution->fresh()->status->value);
        $this->assertSame('0.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }

    public function test_callback_does_not_confirm_when_amount_mismatches(): void
    {
        config(['services.paystack.callback_url' => 'http://localhost:5173/member/contribute/result']);

        $this->fakePaystack([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'IWH-SAV-TAMPERED',
                    'status' => 'success',
                    'currency' => 'NGN',
                    'amount' => 10000, // 100 NGN instead of 15,100 NGN
                ],
            ], 200),
        ]);

        $member = $this->memberWithTarget('15000');
        $contribution = $this->pendingContribution($member, '15000');

        $this->get('/api/v1/payments/paystack/callback?trxref='.$contribution->reference.'&reference='.$contribution->reference)
            ->assertRedirect('http://localhost:5173/member/contribute/result?trxref='.$contribution->reference.'&reference='.$contribution->reference);

        $this->assertSame('pending', $contribution->fresh()->status->value);
        $this->assertSame('0.00', $member->savingsMonths()->firstOrFail()->savedAmount());
    }
}
