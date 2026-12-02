<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Enums\WalletTransactionType;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\PayoutBankAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PayoutDisbursementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function finance(): User
    {
        $user = User::factory()->staff()->create();
        $user->givePermissionTo(Permissions::INTEREST_DISBURSE);

        return $user;
    }

    private function member(): User
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function config(User $maker, InterestConfigStatus $status = InterestConfigStatus::APPROVED): InterestConfig
    {
        return InterestConfig::create([
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 10.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
            'status' => $status,
            'created_by_id' => $maker->id,
        ]);
    }

    private function payout(InterestConfig $config, User $member, string $total = '110000.00'): InterestPayout
    {
        $entry = InterestEntry::create([
            'interest_config_id' => $config->id,
            'member_id' => $member->id,
            'total_contributions' => $total,
            'share_percent' => '50.0000',
            'applied_rate' => '10.00',
            'interest_amount' => '0.00',
            'status' => InterestEntryStatus::ELIGIBLE,
        ]);

        return InterestPayout::create([
            'interest_config_id' => $config->id,
            'interest_entry_id' => $entry->id,
            'member_id' => $member->id,
            'savings_amount' => $total,
            'interest_amount' => '0.00',
            'total_payout' => $total,
            'status' => InterestPayoutStatus::PENDING,
        ]);
    }

    private function url(InterestConfig $config): string
    {
        return "/api/v1/admin/interest/{$config->id}/payouts/disburse";
    }

    public function test_guests_and_users_without_permission_cannot_disburse(): void
    {
        $config = $this->config($this->finance());

        $this->postJson($this->url($config))->assertUnauthorized();
        $this->actingAs(User::factory()->staff()->create())->postJson($this->url($config))->assertForbidden();
    }

    public function test_disbursing_credits_each_member_wallet_and_completes_the_batch(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance);

        $first = $this->member();
        $second = $this->member();
        Wallet::create(['member_id' => $first->id, 'balance' => '500.00']);

        $firstPayout = $this->payout($config, $first, '110000.50');
        $this->payout($config, $second, '25000.00');

        $this->actingAs($finance)
            ->postJson($this->url($config))
            ->assertOk()
            ->assertJsonPath('data.credited_count', 2)
            ->assertJsonPath('data.total_amount', '135000.50');

        $this->assertSame('110500.50', $first->wallet()->first()->balance);
        $this->assertSame('25000.00', $second->wallet()->first()->balance);
        $this->assertSame(InterestConfigStatus::COMPLETED, $config->fresh()->status);

        $transaction = WalletTransaction::query()->where('member_id', $first->id)->sole();
        $this->assertSame(WalletTransactionType::PAYOUT, $transaction->type);
        $this->assertTrue(Str::isUuid($transaction->id));

        $firstPayout->refresh();
        $this->assertSame(InterestPayoutStatus::PAID, $firstPayout->status);
        $this->assertSame($transaction->reference, $firstPayout->proof_reference);
        $this->assertNotNull($firstPayout->paid_at);

        $this->assertDatabaseHas('audit_logs', ['action' => 'interest.payout.credited', 'auditable_id' => $firstPayout->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'interest.payout.disbursed', 'auditable_id' => $config->id]);
        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $first->id, 'title' => 'Payout added to your wallet']);
    }

    public function test_disbursing_twice_does_not_pay_twice(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance);
        $member = $this->member();
        $this->payout($config, $member);

        $this->actingAs($finance)->postJson($this->url($config))->assertOk();
        $this->actingAs($finance)->postJson($this->url($config))->assertStatus(422);

        $this->assertSame('110000.00', $member->wallet()->first()->balance);
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_already_paid_payouts_are_skipped(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance, InterestConfigStatus::DISBURSING);
        $paid = $this->member();
        $unpaid = $this->member();
        $this->payout($config, $paid)->update(['status' => InterestPayoutStatus::PAID]);
        $this->payout($config, $unpaid);

        $this->actingAs($finance)
            ->postJson($this->url($config))
            ->assertOk()
            ->assertJsonPath('data.credited_count', 1);

        $this->assertNull($paid->wallet()->first());
        $this->assertSame('110000.00', $unpaid->wallet()->first()->balance);
    }

    public function test_unapproved_or_empty_batches_cannot_be_disbursed(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance, InterestConfigStatus::SUBMITTED);
        $this->payout($config, $this->member());

        $this->actingAs($finance)->postJson($this->url($config))->assertStatus(422);

        $config->payouts()->delete();
        $config->update(['status' => InterestConfigStatus::APPROVED]);

        $this->actingAs($finance)->postJson($this->url($config))->assertStatus(422);
        $this->assertSame(0, WalletTransaction::query()->count());
    }

    public function test_member_sees_the_payout_as_money_in_and_can_request_a_withdrawal(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance);
        $member = $this->member();
        $this->payout($config, $member);

        $this->actingAs($finance)->postJson($this->url($config))->assertOk();

        $this->actingAs($member)
            ->getJson('/api/v1/wallet/transactions?filter=money_in')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'payout')
            ->assertJsonPath('data.0.type_label', 'Savings payout');

        $this->actingAs($member)
            ->getJson('/api/v1/activity?filter=payouts')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        PayoutBankAccount::factory()->create(['user_id' => $member->id]);

        $this->actingAs($member)
            ->postJson('/api/v1/wallet/withdraw', ['amount' => 100000])
            ->assertCreated();
    }

    public function test_only_a_super_admin_can_delete_a_disbursed_configuration(): void
    {
        $admin = User::factory()->staff()->create();
        $admin->assignRole(Roles::SUPER_ADMIN);
        $config = $this->config($admin);
        $member = $this->member();
        $this->payout($config, $member);

        $this->actingAs($admin)->postJson($this->url($config))->assertOk();

        $finance = User::factory()->staff()->create();
        $finance->assignRole(Roles::FINANCE);

        $this->actingAs($finance)
            ->deleteJson("/api/v1/admin/interest/{$config->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('interest_configs', ['id' => $config->id]);

        $this->actingAs($admin)
            ->deleteJson("/api/v1/admin/interest/{$config->id}")
            ->assertOk();

        // Everything that belonged to it goes; the money already in the wallet stays
        $this->assertDatabaseMissing('interest_configs', ['id' => $config->id]);
        $this->assertDatabaseCount('interest_payouts', 0);
        $this->assertDatabaseCount('interest_entries', 0);
        $this->assertDatabaseHas('wallet_transactions', ['member_id' => $member->id, 'type' => 'payout']);

        $log = \App\Models\AuditLog::where('action', 'interest.config.deleted')->sole();
        $this->assertSame(1, $log->payload['paid_payouts']);
    }

    public function test_forfeited_members_receive_their_savings_without_interest(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance);
        $eligible = $this->member();
        $forfeited = $this->member();
        $nothingSaved = $this->member();

        foreach ([
            [$eligible, '100000.00', '10000.00', InterestEntryStatus::ELIGIBLE],
            // A stray interest figure on a forfeited entry must still not be paid
            [$forfeited, '80000.00', '8000.00', InterestEntryStatus::FORFEITED],
            [$nothingSaved, '0.00', '0.00', InterestEntryStatus::FORFEITED],
        ] as [$member, $saved, $interest, $status]) {
            InterestEntry::create([
                'interest_config_id' => $config->id,
                'member_id' => $member->id,
                'total_contributions' => $saved,
                'share_percent' => '0.0000',
                'applied_rate' => '10.00',
                'interest_amount' => $interest,
                'status' => $status,
            ]);
        }

        $this->actingAs($finance)
            ->postJson("/api/v1/admin/interest/{$config->id}/payouts")
            ->assertCreated()
            ->assertJsonPath('data.batch.members_count', 2);

        $this->actingAs($finance)
            ->postJson($this->url($config))
            ->assertOk()
            ->assertJsonPath('data.total_amount', '190000.00');

        $this->assertSame('110000.00', $eligible->wallet()->first()->balance);
        $this->assertSame('80000.00', $forfeited->wallet()->first()->balance);
        $this->assertNull($nothingSaved->wallet()->first());
        $this->assertSame('2026 savings payout', $forfeited->walletTransactions()->sole()->note);
        $this->assertSame('2026 savings and interest payout', $eligible->walletTransactions()->sole()->note);
    }

    public function test_manual_payment_endpoints_no_longer_exist(): void
    {
        $finance = $this->finance();
        $config = $this->config($finance);
        $payout = $this->payout($config, $this->member());

        foreach (['mark-paid', 'mark-failed', 'retry'] as $action) {
            $this->actingAs($finance)
                ->postJson("/api/v1/admin/interest/{$config->id}/payouts/{$payout->id}/{$action}")
                ->assertNotFound();
        }
    }
}
