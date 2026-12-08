<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Savings;

use App\Models\AuditLog;
use App\Models\BankTransferPayment;
use App\Models\InAppNotification;
use App\Models\PlatformSetting;
use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BankTransferTestHelpers;
use Tests\TestCase;

class BankTransferContributionTest extends TestCase
{
    use BankTransferTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBankTransfers();

        // No bank transfer step may ever reach Paystack
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->tearDownBankTransfers();

        parent::tearDown();
    }

    public function test_guests_cannot_reach_any_member_endpoint(): void
    {
        $id = (string) Str::uuid();

        $this->getJson(self::TRANSFERS)->assertUnauthorized();
        $this->postJson(self::TRANSFERS, ['amount' => 5000])->assertUnauthorized();
        $this->postJson(self::TRANSFERS.'/'.$id.'/paid')->assertUnauthorized();
        $this->postJson(self::TRANSFERS.'/'.$id.'/cancel')->assertUnauthorized();
    }

    public function test_accounts_without_the_savings_permissions_are_forbidden(): void
    {
        $id = (string) Str::uuid();
        // Staff accounts do not save, so they hold no member savings permissions
        $staff = $this->staffUser(Roles::SUPPORT);

        $this->authed($staff)->getJson(self::TRANSFERS)->assertForbidden();
        $this->authed($staff)->postJson(self::TRANSFERS, ['amount' => 5000])->assertForbidden();
        $this->authed($staff)->postJson(self::TRANSFERS.'/'.$id.'/paid')->assertForbidden();
        $this->authed($staff)->postJson(self::TRANSFERS.'/'.$id.'/cancel')->assertForbidden();
    }

    public function test_starting_a_transfer_issues_a_code_and_shows_the_company_account(): void
    {
        $member = $this->memberUser();

        $response = $this->authed($member)
            ->postJson(self::TRANSFERS, ['amount' => '5000'])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.bank_account.bank_name', 'Access Bank')
            ->assertJsonPath('data.bank_account.account_number', '0123456789')
            ->assertJsonPath('data.bank_account.account_name', 'Iconic Wealth Hub');

        $data = $response->json('data');

        $this->assertTrue(Str::isUuid($data['id']));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{5}$/', $data['narration_code']);

        $contribution = SavingsContribution::query()->where('reference', $data['reference'])->firstOrFail();

        $this->assertTrue(Str::isUuid($contribution->id));
        $this->assertSame('bank_transfer', $contribution->channel);
        $this->assertSame('pending', $contribution->status->value);
        $this->assertDatabaseHas('bank_transfer_payments', [
            'id' => $data['id'],
            'member_id' => $member->id,
            'savings_contribution_id' => $contribution->id,
            'narration_code' => $data['narration_code'],
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.bank_transfer.initiated', 'actor_id' => $member->id]);
    }

    public function test_the_platform_charge_is_added_exactly_like_paystack(): void
    {
        $data = $this->startTransfer($this->memberUser(), '5000');

        // 5,000 saved + the 100 platform charge for the year is what is transferred
        $this->assertSame('5100.00', $data['amount']);
        $this->assertSame('5000.00', $data['net_amount']);
        $this->assertSame('100.00', $data['platform_charge']);
    }

    public function test_a_zero_platform_charge_means_nothing_extra_to_transfer(): void
    {
        SavingsCycle::forYear(2026)?->update(['platform_charge_per_payment' => '0.00']);

        $data = $this->startTransfer($this->memberUser(), '5000');

        $this->assertSame('5000.00', $data['amount']);
        $this->assertSame('0.00', $data['platform_charge']);
    }

    public function test_every_transfer_gets_a_different_code(): void
    {
        $codes = [];

        for ($i = 0; $i < 15; $i++) {
            $codes[] = $this->startTransfer($this->memberUser(), '1000')['narration_code'];
        }

        $this->assertCount(15, array_unique($codes));
    }

    public function test_starting_a_transfer_fails_until_the_company_account_is_set(): void
    {
        PlatformSetting::query()->where('key', 'company_bank_account')->delete();

        $this->authed($this->memberUser())
            ->postJson(self::TRANSFERS, ['amount' => '5000'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('bank_transfer_payments', 0);
    }

    public function test_the_amount_is_validated(): void
    {
        $member = $this->memberUser();

        $this->authed($member)->postJson(self::TRANSFERS, [])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->authed($member)->postJson(self::TRANSFERS, ['amount' => 0])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->authed($member)->postJson(self::TRANSFERS, ['amount' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('amount');
    }

    public function test_a_member_catching_up_must_transfer_at_least_the_cycle_minimum(): void
    {
        $this->travelTo('2026-03-10 09:00:00');
        $member = $this->memberUser();

        $this->authed($member)->postJson(self::TRANSFERS, ['amount' => '5000'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->authed($member)->postJson(self::TRANSFERS, ['amount' => '10000'])->assertCreated();
    }

    public function test_starting_a_new_transfer_cancels_the_unsubmitted_one(): void
    {
        $member = $this->memberUser();

        $first = $this->startTransfer($member, '1000');
        $second = $this->startTransfer($member, '2000');

        $this->assertNotSame($first['narration_code'], $second['narration_code']);
        $this->assertDatabaseHas('bank_transfer_payments', ['id' => $first['id'], 'status' => 'cancelled']);
        $this->assertDatabaseHas('bank_transfer_payments', ['id' => $second['id'], 'status' => 'pending']);
        $this->assertDatabaseHas('savings_contributions', ['reference' => $first['reference'], 'status' => 'failed', 'failure_reason' => 'superseded']);
        // The member is not told a "payment failed" for something they chose to replace
        $this->assertSame(0, InAppNotification::query()->where('user_id', $member->id)->count());
    }

    public function test_a_transfer_already_marked_as_paid_is_not_cancelled_by_a_new_one(): void
    {
        $member = $this->memberUser();

        $first = $this->startTransfer($member, '1000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$first['id'].'/paid')->assertOk();
        $this->startTransfer($member, '2000');

        $this->assertDatabaseHas('bank_transfer_payments', ['id' => $first['id'], 'status' => 'awaiting_approval']);
    }

    public function test_marking_as_paid_moves_it_to_awaiting_approval_and_notifies_only_approvers(): void
    {
        $member = $this->memberUser();
        $admin = $this->staffUser(Roles::ADMIN);
        $finance = $this->staffUser(Roles::FINANCE);
        $support = $this->staffUser(Roles::SUPPORT);
        $data = $this->startTransfer($member, '5000');

        $this->authed($member)
            ->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_approval')
            ->assertJsonPath('data.status_label', 'Awaiting approval');

        $this->assertNotNull(BankTransferPayment::query()->findOrFail($data['id'])->marked_paid_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.bank_transfer.submitted', 'actor_id' => $member->id]);

        foreach ([$admin, $finance] as $approver) {
            $notice = InAppNotification::query()
                ->where('user_id', $approver->id)
                ->where('event', 'bank_transfer_awaiting_approval')
                ->first();

            $this->assertNotNull($notice);
            $this->assertStringContainsString($data['narration_code'], $notice->message);
        }

        $this->assertSame(0, InAppNotification::query()->where('user_id', $support->id)->count());
    }

    public function test_marking_as_paid_twice_changes_and_notifies_nothing_more(): void
    {
        $member = $this->memberUser();
        $this->staffUser(Roles::ADMIN);
        $data = $this->startTransfer($member, '5000');

        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')->assertOk();
        $markedAt = BankTransferPayment::query()->findOrFail($data['id'])->marked_paid_at;

        $this->travelTo('2026-01-11 09:00:00');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')->assertOk();

        $this->assertEquals($markedAt, BankTransferPayment::query()->findOrFail($data['id'])->marked_paid_at);
        $this->assertSame(1, InAppNotification::query()->where('event', 'bank_transfer_awaiting_approval')->count());
    }

    public function test_a_member_cannot_touch_someone_elses_transfer(): void
    {
        $data = $this->startTransfer($this->memberUser(), '5000');
        $stranger = $this->memberUser();

        $this->authed($stranger)->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')->assertNotFound();
        $this->authed($stranger)->postJson(self::TRANSFERS.'/'.$data['id'].'/cancel')->assertNotFound();
        $this->assertDatabaseHas('bank_transfer_payments', ['id' => $data['id'], 'status' => 'pending']);
    }

    public function test_cancelling_keeps_the_code_on_record_and_blocks_later_steps(): void
    {
        $member = $this->memberUser();
        $data = $this->startTransfer($member, '5000');

        $this->authed($member)
            ->postJson(self::TRANSFERS.'/'.$data['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('bank_transfer_payments', ['id' => $data['id'], 'narration_code' => $data['narration_code']]);
        $this->assertDatabaseHas('savings_contributions', ['reference' => $data['reference'], 'status' => 'failed']);
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')->assertStatus(422);
    }

    public function test_a_transfer_that_is_awaiting_approval_cannot_be_cancelled(): void
    {
        $member = $this->memberUser();
        $data = $this->startTransfer($member, '5000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')->assertOk();

        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/cancel')->assertStatus(422);
    }

    public function test_the_members_list_shows_only_their_own_and_can_be_filtered_and_searched(): void
    {
        $member = $this->memberUser();
        $other = $this->memberUser();
        $cancelled = $this->startTransfer($member, '1000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$cancelled['id'].'/cancel')->assertOk();
        $current = $this->startTransfer($member, '2000');
        $this->startTransfer($other, '3000');

        $this->authed($member)->getJson(self::TRANSFERS)
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.last_page', 1);

        $this->authed($member)->getJson(self::TRANSFERS.'?status=pending')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $current['id']);

        $this->authed($member)->getJson(self::TRANSFERS.'?search='.$cancelled['narration_code'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $cancelled['id']);

        $this->authed($member)->getJson(self::TRANSFERS.'?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_the_contributions_list_shows_the_transfer_behind_a_contribution_and_finds_it_by_code(): void
    {
        $member = $this->memberUser();
        $transfer = $this->startTransfer($member, '5000');

        // Same member, a payment through Paystack: no transfer behind it
        SavingsContribution::query()->create([
            'member_id' => $member->id,
            'savings_month_id' => SavingsContribution::query()->where('reference', $transfer['reference'])->firstOrFail()->savings_month_id,
            'reference' => 'IWH-SAV-PAYSTACK-1',
            'amount' => '1100.00',
            'platform_charge' => '100.00',
            'net_amount' => '1000.00',
            'channel' => 'paystack',
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();

        $response = $this->authed($member)->getJson('/api/v1/savings/contributions')->assertOk();

        $byReference = collect($response->json('data'))->keyBy('reference');

        // Still "pending" as a contribution, but the transfer tells the member it is awaiting approval
        $this->assertSame('pending', $byReference[$transfer['reference']]['status']);
        $this->assertSame([
            'id' => $transfer['id'],
            'narration_code' => $transfer['narration_code'],
            'status' => 'awaiting_approval',
            'status_label' => 'Awaiting approval',
        ], $byReference[$transfer['reference']]['bank_transfer']);
        $this->assertNull($byReference['IWH-SAV-PAYSTACK-1']['bank_transfer']);

        // The narration code finds it even though nothing has been approved yet
        $this->authed($member)->getJson('/api/v1/savings/contributions?search='.$transfer['narration_code'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', $transfer['reference']);
    }

    public function test_a_transfer_stays_out_of_the_payment_history_until_the_member_confirms_it(): void
    {
        $member = $this->memberUser();
        $admin = $this->staffUser(Roles::ADMIN);

        $cancelled = $this->startTransfer($member, '2000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$cancelled['id'].'/cancel')->assertOk();
        $started = $this->startTransfer($member, '5000');
        $contributionId = BankTransferPayment::query()->findOrFail($started['id'])->savings_contribution_id;

        // Neither the open code nor the cancelled one is a contribution the member has made
        $this->authed($member)->getJson('/api/v1/savings/contributions')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertStringNotContainsString($started['reference'], $this->authed($member)->getJson('/api/v1/activity')->assertOk()->getContent());
        $this->assertStringNotContainsString($contributionId, $this->authed($admin)->getJson('/api/v1/admin/transactions')->assertOk()->getContent());

        // They are still visible as transfers
        $this->authed($member)->getJson(self::TRANSFERS)->assertOk()->assertJsonPath('meta.total', 2);

        // Once the member confirms they paid, it appears as a pending contribution
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$started['id'].'/paid')->assertOk();

        $this->authed($member)->getJson('/api/v1/savings/contributions')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', $started['reference'])
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.bank_transfer.status', 'awaiting_approval');
        $this->assertStringContainsString($started['reference'], $this->authed($member)->getJson('/api/v1/activity')->assertOk()->getContent());
        $this->assertStringContainsString($contributionId, $this->authed($admin)->getJson('/api/v1/admin/transactions')->assertOk()->getContent());

        // And the admin sees it waiting for approval
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=awaiting_approval')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $started['id']);
    }

    public function test_a_rejected_transfer_shows_in_the_history_as_failed(): void
    {
        $member = $this->memberUser();
        $admin = $this->staffUser(Roles::ADMIN);
        $transfer = $this->startTransfer($member, '5000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$transfer['id'].'/paid')->assertOk();
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/reject', ['reason' => 'Not received'])->assertOk();

        $this->authed($member)->getJson('/api/v1/savings/contributions')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.bank_transfer.status', 'rejected');
    }

    public function test_the_standalone_list_still_works_but_is_marked_deprecated(): void
    {
        $member = $this->memberUser();
        $this->startTransfer($member, '5000');

        $this->authed($member)->getJson(self::TRANSFERS)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertHeader('Deprecation', 'true');
    }

    public function test_the_members_list_validates_its_query(): void
    {
        $member = $this->memberUser();

        $this->authed($member)->getJson(self::TRANSFERS.'?per_page=500')->assertStatus(422)->assertJsonValidationErrors('per_page');
        $this->authed($member)->getJson(self::TRANSFERS.'?status=unknown')->assertStatus(422)->assertJsonValidationErrors('status');
        $this->authed($member)->getJson(self::TRANSFERS.'?from=2026-02-01&to=2026-01-01')->assertStatus(422)->assertJsonValidationErrors('to');
    }

    public function test_a_paystack_payment_labelled_bank_transfer_by_the_client_is_still_verified_with_paystack(): void
    {
        $member = $this->memberUser();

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
            'api.paystack.co/transaction/verify/*' => fn ($request) => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'reference' => rawurldecode(Str::afterLast($request->url(), '/')),
                    'status' => 'success',
                    'currency' => 'NGN',
                    // 5,000 saved + 100 platform charge, in kobo
                    'amount' => 510000,
                ],
            ], 200),
        ]);

        // The channel is only a label: here it is Paystack's own "bank transfer" option
        $reference = $this->authed($member)
            ->postJson('/api/v1/savings/contributions', ['amount' => '5000', 'channel' => 'bank_transfer'])
            ->assertCreated()
            ->json('data.contribution.reference');

        $this->authed($member)
            ->postJson('/api/v1/savings/contributions/'.$reference.'/verify')
            ->assertOk();

        $this->assertDatabaseHas('savings_contributions', ['reference' => $reference, 'status' => 'confirmed']);
    }

    public function test_the_paystack_verify_endpoint_ignores_a_bank_transfer_contribution(): void
    {
        $member = $this->memberUser();
        $data = $this->startTransfer($member, '5000');

        // Http::preventStrayRequests() would fail this test if Paystack were asked
        $this->authed($member)
            ->postJson('/api/v1/savings/contributions/'.$data['reference'].'/verify')
            ->assertOk();

        $this->assertDatabaseHas('savings_contributions', ['reference' => $data['reference'], 'status' => 'pending']);
        $this->assertSame(0, AuditLog::query()->where('action', 'savings.contribution.failed')->count());
    }
}
