<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\NotificationEvent;
use App\Models\AuditLog;
use App\Models\BankTransferPayment;
use App\Models\InAppNotification;
use App\Models\PlatformSetting;
use App\Support\Roles;
use Database\Seeders\NotificationSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BankTransferTestHelpers;
use Tests\TestCase;

class BankTransferReviewTest extends TestCase
{
    use BankTransferTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpBankTransfers();
        $this->seed(NotificationSettingSeeder::class);

        // Approving or rejecting a transfer never calls Paystack
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->tearDownBankTransfers();

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function submittedTransfer(string $amount = '5000'): array
    {
        $member = $this->memberUser();
        $data = $this->startTransfer($member, $amount);
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/paid')->assertOk();

        return [...$data, 'member' => $member];
    }

    public function test_guests_cannot_reach_any_admin_endpoint(): void
    {
        $id = (string) Str::uuid();

        $this->getJson(self::ADMIN_TRANSFERS)->assertUnauthorized();
        $this->postJson(self::ADMIN_TRANSFERS.'/'.$id.'/approve')->assertUnauthorized();
        $this->postJson(self::ADMIN_TRANSFERS.'/'.$id.'/reject', ['reason' => 'No funds'])->assertUnauthorized();
        $this->getJson(self::ACCOUNT)->assertUnauthorized();
        $this->putJson(self::ACCOUNT, [])->assertUnauthorized();
    }

    public function test_members_and_staff_without_the_permission_are_forbidden(): void
    {
        $id = (string) Str::uuid();

        foreach ([$this->memberUser(), $this->staffUser(Roles::SUPPORT)] as $user) {
            $this->authed($user)->getJson(self::ADMIN_TRANSFERS)->assertForbidden();
            $this->authed($user)->postJson(self::ADMIN_TRANSFERS.'/'.$id.'/approve')->assertForbidden();
            $this->authed($user)->postJson(self::ADMIN_TRANSFERS.'/'.$id.'/reject', ['reason' => 'No funds'])->assertForbidden();
            $this->authed($user)->getJson(self::ACCOUNT)->assertForbidden();
            $this->authed($user)->putJson(self::ACCOUNT, [])->assertForbidden();
        }
    }

    public function test_admin_finance_and_super_admin_can_review_but_only_admins_can_configure(): void
    {
        $this->submittedTransfer();

        foreach ([Roles::ADMIN, Roles::FINANCE, Roles::SUPER_ADMIN] as $role) {
            $this->authed($this->staffUser($role))->getJson(self::ADMIN_TRANSFERS)->assertOk();
            $this->authed($this->staffUser($role))->getJson(self::ACCOUNT)->assertOk();
        }

        $account = ['bank_name' => 'GTBank', 'account_number' => '0987654321', 'account_name' => 'Iconic Wealth Hub'];

        $this->authed($this->staffUser(Roles::FINANCE))->putJson(self::ACCOUNT, $account)->assertForbidden();
        $this->authed($this->staffUser(Roles::ADMIN))->putJson(self::ACCOUNT, $account)->assertOk();
        $this->authed($this->staffUser(Roles::SUPER_ADMIN))->putJson(self::ACCOUNT, $account)->assertOk();
    }

    public function test_the_list_shows_who_paid_and_can_be_searched_by_narration_code(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $first = $this->submittedTransfer('5000');
        $second = $this->submittedTransfer('7000');

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?search='.$first['narration_code'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $first['id'])
            ->assertJsonPath('data.0.narration_code', $first['narration_code'])
            ->assertJsonPath('data.0.member.member_id', $first['member']->member_id)
            ->assertJsonPath('data.0.member.email', $first['member']->email);

        $this->assertTrue(Str::isUuid($first['id']));

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?search='.$second['reference'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $second['id']);

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?search='.$first['member']->email)
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_the_list_filters_by_status_and_reports_counts_per_status(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $waiting = $this->submittedTransfer();
        $paid = $this->submittedTransfer();
        $rejected = $this->submittedTransfer();
        // Transfers the member has not confirmed yet never reach the admin
        $unpaid = $this->startTransfer($this->memberUser(), '1000');
        $cancelledMember = $this->memberUser();
        $cancelled = $this->startTransfer($cancelledMember, '1000');
        $this->authed($cancelledMember)->postJson(self::TRANSFERS.'/'.$cancelled['id'].'/cancel')->assertOk();

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$paid['id'].'/approve')->assertOk();
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$rejected['id'].'/reject', ['reason' => 'Not received'])->assertOk();

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=awaiting_approval')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $waiting['id'])
            ->assertJsonPath('meta.counts.all', 3)
            ->assertJsonPath('meta.counts.awaiting_approval', 1)
            ->assertJsonPath('meta.counts.paid', 1)
            ->assertJsonPath('meta.counts.rejected', 1)
            ->assertJsonMissingPath('meta.counts.pending')
            ->assertJsonMissingPath('meta.counts.cancelled');

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=paid')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $paid['id'])
            ->assertJsonPath('data.0.status', 'paid');

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS)
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        // Searching by the code of a transfer that is not confirmed finds nothing either
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?search='.$unpaid['narration_code'])
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        // There is no pending or cancelled stage to filter by
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=pending')->assertStatus(422)->assertJsonValidationErrors('status');
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=cancelled')->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_the_list_is_paginated_and_validates_its_query(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $this->submittedTransfer();
        $this->submittedTransfer();
        $this->submittedTransfer();

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(1, 'data');

        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?per_page=500')->assertStatus(422)->assertJsonValidationErrors('per_page');
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?status=unknown')->assertStatus(422)->assertJsonValidationErrors('status');
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?search='.str_repeat('a', 101))->assertStatus(422)->assertJsonValidationErrors('search');
        $this->authed($admin)->getJson(self::ADMIN_TRANSFERS.'?from=2026-02-01&to=2026-01-01')->assertStatus(422)->assertJsonValidationErrors('to');
    }

    public function test_approving_counts_the_contribution_like_a_paystack_confirmation(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $transfer = $this->submittedTransfer('5000');
        $member = $transfer['member'];

        $this->authed($admin)
            ->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.contribution_status', 'confirmed')
            ->assertJsonPath('data.reviewed_by', $admin->full_name);

        $this->assertDatabaseHas('savings_contributions', [
            'reference' => $transfer['reference'],
            'status' => 'confirmed',
            'net_amount' => '5000.00',
            'platform_charge' => '100.00',
            'gateway_reference' => $transfer['narration_code'],
        ]);

        // The money is in the member's January savings
        $this->assertSame('5000.00', $member->savingsMonths()->where('month', 1)->firstOrFail()->savedAmount());

        $payment = BankTransferPayment::query()->findOrFail($transfer['id']);
        $this->assertSame($admin->id, $payment->reviewed_by_id);
        $this->assertNotNull($payment->reviewed_at);

        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.bank_transfer.approved', 'actor_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.contribution.confirmed']);
        $this->assertSame('bank_transfer', AuditLog::query()->where('action', 'savings.contribution.confirmed')->firstOrFail()->payload['source']);

        $this->assertTrue(InAppNotification::query()
            ->where('user_id', $member->id)
            ->where('event', NotificationEvent::PAYMENT_RECEIVED->value)
            ->exists());
    }

    public function test_the_contribution_is_dated_from_when_the_member_said_they_paid(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $transfer = $this->submittedTransfer('5000');

        $this->travelTo('2026-01-20 15:30:00');
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')->assertOk();

        $confirmedAt = BankTransferPayment::query()->findOrFail($transfer['id'])->contribution->confirmed_at;

        $this->assertTrue($confirmedAt->equalTo(Carbon::parse('2026-01-10 09:00:00')));
    }

    public function test_approving_twice_never_counts_the_money_twice(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $transfer = $this->submittedTransfer('5000');

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')->assertOk();
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/approve')
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertSame(1, AuditLog::query()->where('action', 'savings.bank_transfer.approved')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'savings.contribution.confirmed')->count());
        $this->assertSame('5000.00', $transfer['member']->savingsMonths()->where('month', 1)->firstOrFail()->savedAmount());
    }

    public function test_a_transfer_the_member_has_not_confirmed_cannot_be_approved_or_rejected(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $data = $this->startTransfer($this->memberUser(), '5000');

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$data['id'].'/approve')->assertStatus(422);
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$data['id'].'/reject', ['reason' => 'Not received'])->assertStatus(422);

        $this->assertDatabaseHas('bank_transfer_payments', ['id' => $data['id'], 'status' => 'pending']);
        $this->assertDatabaseHas('savings_contributions', ['reference' => $data['reference'], 'status' => 'pending']);
    }

    public function test_rejecting_needs_a_reason_fails_the_contribution_and_tells_the_member(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $transfer = $this->submittedTransfer('5000');
        $member = $transfer['member'];

        $this->authed($admin)
            ->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/reject', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->authed($admin)
            ->postJson(self::ADMIN_TRANSFERS.'/'.$transfer['id'].'/reject', ['reason' => 'No matching credit on the statement'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'No matching credit on the statement');

        $this->assertDatabaseHas('savings_contributions', [
            'reference' => $transfer['reference'],
            'status' => 'failed',
            'failure_reason' => 'No matching credit on the statement',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.bank_transfer.rejected', 'actor_id' => $admin->id]);
        $this->assertTrue(InAppNotification::query()
            ->where('user_id', $member->id)
            ->where('event', NotificationEvent::PAYMENT_FAILED->value)
            ->exists());
        $this->assertSame(0, $member->savingsMonths()->where('month', 1)->firstOrFail()->contributions()->where('status', 'confirmed')->count());
    }

    public function test_a_rejected_transfer_cannot_be_approved_and_an_approved_one_cannot_be_rejected(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $rejected = $this->submittedTransfer();
        $approved = $this->submittedTransfer();

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$rejected['id'].'/reject', ['reason' => 'Not received'])->assertOk();
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$approved['id'].'/approve')->assertOk();

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$rejected['id'].'/approve')->assertStatus(422)->assertJsonPath('success', false);
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$approved['id'].'/reject', ['reason' => 'Changed my mind'])->assertStatus(422);

        $this->assertDatabaseHas('savings_contributions', ['reference' => $rejected['reference'], 'status' => 'failed']);
        $this->assertDatabaseHas('savings_contributions', ['reference' => $approved['reference'], 'status' => 'confirmed']);
    }

    public function test_a_cancelled_transfer_cannot_be_approved(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);
        $member = $this->memberUser();
        $data = $this->startTransfer($member, '5000');
        $this->authed($member)->postJson(self::TRANSFERS.'/'.$data['id'].'/cancel')->assertOk();

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.$data['id'].'/approve')->assertStatus(422);
    }

    public function test_an_unknown_transfer_is_not_found(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);

        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.Str::uuid().'/approve')->assertNotFound();
        $this->authed($admin)->postJson(self::ADMIN_TRANSFERS.'/'.Str::uuid().'/reject', ['reason' => 'Not found'])->assertNotFound();
    }

    public function test_the_company_account_can_be_viewed_and_updated(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);

        $this->authed($admin)->getJson(self::ACCOUNT)
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'Access Bank')
            ->assertJsonPath('data.account_number', '0123456789');

        $this->authed($admin)
            ->putJson(self::ACCOUNT, ['bank_name' => 'GTBank', 'account_number' => '0987654321', 'account_name' => 'Iconic Wealth Hub Ltd'])
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'GTBank');

        $this->assertSame('0987654321', PlatformSetting::query()->where('key', 'company_bank_account')->firstOrFail()->value['account_number']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'savings.bank_transfer.account_updated', 'actor_id' => $admin->id]);

        // New transfers show the new account; old ones keep the account they were told to pay
        $first = $this->startTransfer($this->memberUser(), '1000');
        $this->assertSame('GTBank', $first['bank_account']['bank_name']);
    }

    public function test_the_company_account_is_validated(): void
    {
        $admin = $this->staffUser(Roles::ADMIN);

        $this->authed($admin)->putJson(self::ACCOUNT, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_name', 'account_number', 'account_name']);

        $this->authed($admin)
            ->putJson(self::ACCOUNT, ['bank_name' => 'GTBank', 'account_number' => '12345', 'account_name' => 'Iconic'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('account_number');
    }

    public function test_the_account_is_empty_until_an_admin_sets_it(): void
    {
        PlatformSetting::query()->where('key', 'company_bank_account')->delete();

        $this->authed($this->staffUser(Roles::ADMIN))->getJson(self::ACCOUNT)
            ->assertOk()
            ->assertJsonPath('data', null);
    }
}
