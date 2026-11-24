<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InterestPayoutTest extends TestCase
{
    use RefreshDatabase;

    private const PAYOUTS_URL = '/api/v1/admin/payouts';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function financeAdmin(string $first = 'Adaeze', string $last = 'Okafor'): User
    {
        $user = User::factory()->staff()->create([
            'first_name' => $first,
            'last_name'  => $last,
        ]);
        $user->givePermissionTo(Permissions::INTEREST_DISBURSE);

        return $user;
    }

    private function createBatchWithPayouts(
        int $year,
        InterestConfigStatus $configStatus,
        User $maker,
        ?User $checker,
        array $payoutStatuses
    ): InterestConfig {
        $config = InterestConfig::create([
            'year'               => $year,
            'savings_start'      => "{$year}-01-01",
            'savings_end'        => "{$year}-11-30",
            'contribution_close' => "{$year}-12-05",
            'rate'               => 10.00,
            'rounding'           => 'naira',
            'applies_to'         => 'all',
            'proportional_basis' => true,
            'status'             => $configStatus,
            'created_by_id'      => $maker->id,
            'submitted_by_id'    => $maker->id,
            'reviewed_by_id'     => $checker?->id,
            'submitted_at'       => now()->subDays(2),
            'reviewed_at'        => $checker ? now()->subDay() : null,
        ]);

        foreach ($payoutStatuses as $index => $status) {
            $member = User::factory()->member()->create([
                'first_name' => 'Member'.$year,
                'last_name'  => 'User'.$index,
            ]);

            $entry = InterestEntry::create([
                'interest_config_id'  => $config->id,
                'member_id'           => $member->id,
                'total_contributions' => '100000.00',
                'share_percent'       => '50.0000',
                'applied_rate'        => '10.00',
                'interest_amount'     => '10000.00',
                'status'              => InterestEntryStatus::ELIGIBLE,
            ]);

            InterestPayout::create([
                'interest_config_id'      => $config->id,
                'interest_entry_id'       => $entry->id,
                'member_id'               => $member->id,
                'savings_amount'          => '100000.00',
                'interest_amount'         => '10000.00',
                'total_payout'            => '110000.00',
                'status'                  => $status,
                'failure_reason'          => $status === InterestPayoutStatus::FAILED ? 'Bank timeout' : null,
                'payout_account_snapshot' => 'GTBank •••• 100'.$index,
            ]);
        }

        return $config;
    }

    public function test_unauthenticated_and_unauthorized_access_are_blocked(): void
    {
        $staffWithoutPerm = User::factory()->staff()->create();
        $maker = $this->financeAdmin();
        $config = $this->createBatchWithPayouts(
            2026,
            InterestConfigStatus::APPROVED,
            $maker,
            null,
            [InterestPayoutStatus::PENDING]
        );

        $this->getJson(self::PAYOUTS_URL)->assertUnauthorized();
        $this->getJson(self::PAYOUTS_URL.'/items')->assertUnauthorized();
        $this->getJson("/api/v1/admin/interest/{$config->id}/payouts")->assertUnauthorized();
        $this->postJson("/api/v1/admin/interest/{$config->id}/payouts")->assertUnauthorized();

        $this->actingAs($staffWithoutPerm)->getJson(self::PAYOUTS_URL)->assertForbidden();
        $this->actingAs($staffWithoutPerm)->getJson(self::PAYOUTS_URL.'/items')->assertForbidden();
        $this->actingAs($staffWithoutPerm)->getJson("/api/v1/admin/interest/{$config->id}/payouts")->assertForbidden();
        $this->actingAs($staffWithoutPerm)->postJson("/api/v1/admin/interest/{$config->id}/payouts")->assertForbidden();
    }

    public function test_payout_batch_must_be_created_after_approval_and_blocks_duplicates_or_unapproved(): void
    {
        $maker = $this->financeAdmin();
        $member = User::factory()->member()->create();

        $config = InterestConfig::create([
            'year'               => 2026,
            'savings_start'      => '2026-01-01',
            'savings_end'        => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate'               => 5.00,
            'rounding'           => 'naira',
            'applies_to'         => 'all',
            'proportional_basis' => true,
            'status'             => InterestConfigStatus::SUBMITTED,
            'created_by_id'      => $maker->id,
            'submitted_by_id'    => $maker->id,
            'submitted_at'       => now()->subDay(),
            'calculation_run_at' => now()->subDay(),
        ]);

        InterestEntry::create([
            'interest_config_id'  => $config->id,
            'member_id'           => $member->id,
            'total_contributions' => '100000.00',
            'share_percent'       => '100.0000',
            'applied_rate'        => '5.00',
            'interest_amount'     => '5000.00',
            'status'              => InterestEntryStatus::ELIGIBLE,
        ]);

        // Unapproved config cannot create payout batch -> 422
        $this->actingAs($maker)
            ->postJson("/api/v1/admin/interest/{$config->id}/payouts")
            ->assertStatus(422);

        $config->update(['status' => InterestConfigStatus::APPROVED, 'reviewed_at' => now()]);

        // Approved but batch not yet created: GET .../payouts and disburse return 422
        $this->actingAs($maker)->getJson("/api/v1/admin/interest/{$config->id}/payouts")->assertStatus(422);
        $this->actingAs($maker)->postJson("/api/v1/admin/interest/{$config->id}/payouts/disburse")->assertStatus(422);

        // Stage 6: Create payout batch -> 201 and marks payout stage completed
        $this->actingAs($maker)
            ->postJson("/api/v1/admin/interest/{$config->id}/payouts")
            ->assertCreated()
            ->assertJsonPath('data.batch.batch_code', 'PB-2026-12')
            ->assertJsonPath('data.batch.members_count', 1)
            ->assertJsonPath('data.batch.total_payout', 105000)
            ->assertJsonPath('data.config.wizard_stages.5.key', 'payout')
            ->assertJsonPath('data.config.wizard_stages.5.status', 'completed')
            ->assertJsonPath('data.config.wizard_stages.6.key', 'notification')
            ->assertJsonPath('data.config.wizard_stages.6.status', 'current');

        // Duplicate batch creation is rejected -> 422
        $this->actingAs($maker)
            ->postJson("/api/v1/admin/interest/{$config->id}/payouts")
            ->assertStatus(422);

        // Now GET .../payouts succeeds -> 200
        $this->actingAs($maker)
            ->getJson("/api/v1/admin/interest/{$config->id}/payouts")
            ->assertOk()
            ->assertJsonCount(1, 'data.payouts')
            ->assertJsonPath('data.summary.members_in_batch', 1);
    }

    public function test_can_list_and_filter_all_payout_batches(): void
    {
        $maker = $this->financeAdmin('Adaeze', 'Okafor');
        $checker = User::factory()->staff()->create(['first_name' => 'Olumide', 'last_name' => 'Bakare']);
        $checker->syncRoles([Roles::SUPER_ADMIN]);

        $batch2026 = $this->createBatchWithPayouts(
            2026,
            InterestConfigStatus::APPROVED,
            $maker,
            null,
            [InterestPayoutStatus::PENDING, InterestPayoutStatus::PENDING]
        );
        $this->createBatchWithPayouts(
            2025,
            InterestConfigStatus::DISBURSING,
            $maker,
            $checker,
            [InterestPayoutStatus::PAID, InterestPayoutStatus::FAILED]
        );
        $this->createBatchWithPayouts(
            2024,
            InterestConfigStatus::COMPLETED,
            $maker,
            $checker,
            [InterestPayoutStatus::PAID]
        );
        $this->createBatchWithPayouts(
            2023,
            InterestConfigStatus::DISBURSING,
            $maker,
            $checker,
            [InterestPayoutStatus::PAID, InterestPayoutStatus::PENDING]
        );

        // List all paginated batches with counts & available_years
        $all = $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.counts.all', 4)
            ->assertJsonPath('meta.counts.awaiting_approval', 1)
            ->assertJsonPath('meta.counts.partial', 1)
            ->assertJsonPath('meta.counts.processing', 1)
            ->assertJsonPath('meta.counts.completed', 1)
            ->assertJsonPath('meta.available_years', [2026, 2025, 2024, 2023]);

        $firstBatch = $all->json('data.0');
        $this->assertSame('PB-2026-12', $firstBatch['batch_code']);
        $this->assertSame('December 2026', $firstBatch['disbursement']);
        $this->assertSame(2, $firstBatch['members_count']);
        $this->assertEquals(220000, $firstBatch['total_payout']);
        $this->assertSame('awaiting_approval', $firstBatch['status']);
        $this->assertSame('Adaeze Okafor', $firstBatch['prepared_by']['name']);
        $this->assertNull($firstBatch['approved_by']);

        // Filter by status=partial -> only 2025
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'?status=partial')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.batch_code', 'PB-2025-12')
            ->assertJsonPath('data.0.status_label', 'Partial')
            ->assertJsonPath('data.0.approved_by.name', 'Olumide Bakare');

        // Filter by status=processing -> only 2023
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'?status=processing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.batch_code', 'PB-2023-12');

        // Filter by year=2024
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'?year=2024')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'completed');

        // Search by batch code PB-2025-12
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'?search=PB-2025-12')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.year', 2025);

        // Single-config payouts endpoint returns accurate summary counts and pagination meta
        $this->actingAs($maker)
            ->getJson("/api/v1/admin/interest/{$batch2026->id}/payouts?per_page=10")
            ->assertOk()
            ->assertJsonPath('data.summary.counts.all', 2)
            ->assertJsonPath('data.summary.counts.pending', 2)
            ->assertJsonPath('data.summary.counts.paid', 0)
            ->assertJsonPath('data.summary.counts.failed', 0)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_can_list_and_filter_all_individual_payout_items(): void
    {
        $maker = $this->financeAdmin();
        $checker = User::factory()->staff()->create();
        $checker->syncRoles([Roles::SUPER_ADMIN]);

        $batch2026 = $this->createBatchWithPayouts(
            2026,
            InterestConfigStatus::DISBURSING,
            $maker,
            $checker,
            [InterestPayoutStatus::PAID, InterestPayoutStatus::FAILED]
        );
        $this->createBatchWithPayouts(
            2025,
            InterestConfigStatus::COMPLETED,
            $maker,
            $checker,
            [InterestPayoutStatus::PAID]
        );

        // All items across both years
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'/items?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        // Filter by failed across all batches
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL.'/items?status=failed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.year', 2026)
            ->assertJsonPath('data.0.batch_code', 'PB-2026-12')
            ->assertJsonPath('data.0.failure_reason', 'Bank timeout');

        // Filter by year=2025 and interest_config_id
        $this->actingAs($maker)
            ->getJson(self::PAYOUTS_URL."/items?interest_config_id={$batch2026->id}&status=paid")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.interest_config_id', $batch2026->id);
    }

    public function test_can_retrieve_interest_and_payout_history_scoped_to_config(): void
    {
        $maker = $this->financeAdmin('Adaeze', 'Okafor');
        $staffWithoutPerm = User::factory()->staff()->create();

        $config2026 = $this->createBatchWithPayouts(
            2026,
            InterestConfigStatus::DISBURSING,
            $maker,
            null,
            [InterestPayoutStatus::PENDING]
        );
        $config2025 = $this->createBatchWithPayouts(
            2025,
            InterestConfigStatus::DISBURSING,
            $maker,
            null,
            [InterestPayoutStatus::PENDING]
        );

        $payout2026 = $config2026->payouts()->firstOrFail();
        $entry2026 = $config2026->entries()->firstOrFail();
        $payout2025 = $config2025->payouts()->firstOrFail();

        $logger = app(\App\Services\AuditLogger::class);
        $logger->log($maker, 'interest.config.approved', $config2026);
        $logger->log($maker, 'interest.entry.exception-granted', $entry2026);
        $logger->log($maker, 'interest.payout.failed', $payout2026, ['reason' => 'Timeout']);
        // Log on another config that must NOT leak into 2026 history
        $logger->log($maker, 'interest.payout.failed', $payout2025, ['reason' => 'Other year']);

        // Auth checks
        $this->getJson("/api/v1/admin/interest/{$config2026->id}/history")->assertUnauthorized();
        $this->actingAs($staffWithoutPerm)->getJson("/api/v1/admin/interest/{$config2026->id}/history")->assertForbidden();

        // Scoped, paginated history returns only config2026 + its entry & payout logs
        $response = $this->actingAs($maker)
            ->getJson("/api/v1/admin/interest/{$config2026->id}/history?per_page=10")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $actions = array_column($response->json('data'), 'action');
        $this->assertEqualsCanonicalizing([
            'interest.config.approved',
            'interest.entry.exception-granted',
            'interest.payout.failed',
        ], $actions);

        // Search filter works
        $this->actingAs($maker)
            ->getJson("/api/v1/admin/interest/{$config2026->id}/history?search=exception-granted")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', 'interest.entry.exception-granted');
    }
}
