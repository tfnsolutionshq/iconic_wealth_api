<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\NotificationEvent;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Mail\SystemNotificationMail;
use App\Models\InterestConfig;
use App\Models\NotificationSetting;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InterestConfigTest extends TestCase
{
    use RefreshDatabase;

    private const INTEREST_URL = '/api/v1/admin/interest';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function superAdmin(): User
    {
        $superAdmin = User::factory()->staff()->create();
        $superAdmin->syncRoles([Roles::SUPER_ADMIN]);

        return $superAdmin;
    }

    private function createMemberWithSavings(int $year, float $amount): User
    {
        $member = User::factory()->member()->create();

        $month = SavingsMonth::create([
            'member_id' => $member->id,
            'year' => $year,
            'month' => 1,
            'status' => SavingsMonthStatus::LOCKED,
            'target_amount' => 10000,
        ]);

        SavingsContribution::create([
            'savings_month_id' => $month->id,
            'member_id' => $member->id,
            'reference' => 'TEST-REF-' . uniqid(),
            'channel' => 'bank_transfer',
            'amount' => $amount,
            'platform_charge' => 0,
            'net_amount' => $amount,
            'status' => SavingsContributionStatus::CONFIRMED,
        ]);

        return $member;
    }

    public function test_can_create_interest_config_for_all_members(): void
    {
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
        ])->assertCreated();

        $response->assertJsonPath('data.applies_to', 'all');
        $response->assertJsonPath('data.rate_type', 'fixed');
        $response->assertJsonPath('data.selected_members', []);
        $response->assertJsonPath('data.selected_member_ids', []);
    }

    public function test_creating_config_with_selected_requires_member_ids(): void
    {
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'selected',
            'proportional_basis' => true,
        ])->assertStatus(422);

        $response->assertJsonValidationErrors(['member_ids']);
    }

    public function test_can_create_config_for_selected_members(): void
    {
        $admin = $this->superAdmin();
        $member1 = $this->createMemberWithSavings(2026, 50000);
        $member2 = $this->createMemberWithSavings(2026, 30000);

        $response = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'selected',
            'member_ids' => [$member1->id, $member2->id],
            'proportional_basis' => true,
        ])->assertCreated();

        $response->assertJsonPath('data.applies_to', 'selected');
        $this->assertCount(2, $response->json('data.selected_members'));
        $this->assertEqualsCanonicalizing([$member1->id, $member2->id], $response->json('data.selected_member_ids'));

        $this->assertDatabaseHas('interest_config_members', [
            'member_id' => $member1->id,
        ]);
        $this->assertDatabaseHas('interest_config_members', [
            'member_id' => $member2->id,
        ]);
    }

    public function test_calculation_only_affects_selected_members_when_applies_to_is_selected(): void
    {
        $admin = $this->superAdmin();

        $member1 = $this->createMemberWithSavings(2026, 50000);
        $member2 = $this->createMemberWithSavings(2026, 70000);
        $unselectedMember = $this->createMemberWithSavings(2026, 100000);

        $createResponse = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 10.00,
            'rounding' => 'naira',
            'applies_to' => 'selected',
            'member_ids' => [$member1->id, $member2->id],
            'proportional_basis' => true,
        ])->assertCreated();

        $configId = $createResponse->json('data.id');

        // Run calculation
        $calcResponse = $this->actingAs($admin)
            ->postJson(self::INTEREST_URL . "/{$configId}/calculate")
            ->assertOk();

        // Only 2 eligible members in summary, unselected member is not included
        $calcResponse->assertJsonPath('data.eligible', 2);

        // Entries endpoint
        $entriesResponse = $this->actingAs($admin)
            ->getJson(self::INTEREST_URL . "/{$configId}/entries")
            ->assertOk();

        $entries = $entriesResponse->json('data.entries');
        $this->assertCount(2, $entries);

        $memberIdsInEntries = array_column(array_column($entries, 'member'), 'id');
        $this->assertContains($member1->id, $memberIdsInEntries);
        $this->assertContains($member2->id, $memberIdsInEntries);
        $this->assertNotContains($unselectedMember->id, $memberIdsInEntries);
    }

    public function test_updating_applies_to_from_selected_to_all_clears_selected_members(): void
    {
        $admin = $this->superAdmin();
        $member = $this->createMemberWithSavings(2026, 50000);

        $config = InterestConfig::create([
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'selected',
            'proportional_basis' => true,
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => $admin->id,
        ]);
        $config->selectedMembers()->sync([$member->id]);

        $this->assertDatabaseCount('interest_config_members', 1);

        $response = $this->actingAs($admin)
            ->patchJson(self::INTEREST_URL . "/{$config->id}", [
                'applies_to' => 'all',
            ])
            ->assertOk();

        $response->assertJsonPath('data.applies_to', 'all');
        $response->assertJsonPath('data.selected_members', []);
        $this->assertDatabaseCount('interest_config_members', 0);
    }

    public function test_can_create_config_with_valid_ranges(): void
    {
        $admin = $this->superAdmin();

        $response = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate_type' => 'range',
            'ranges' => [
                ['from_amount' => 1000, 'to_amount' => 1200, 'rate' => 5.00],
                ['from_amount' => 1201, 'to_amount' => 1500, 'rate' => 10.00],
            ],
            'rounding' => 'kobo',
            'applies_to' => 'all',
            'proportional_basis' => true,
        ])->assertCreated();

        $response->assertJsonPath('data.rate_type', 'range');
        $this->assertCount(2, $response->json('data.ranges'));
        $response->assertJsonPath('data.ranges.0.from_amount', 1000);
        $response->assertJsonPath('data.ranges.0.to_amount', 1200);
        $response->assertJsonPath('data.ranges.0.rate', 5);
        $response->assertJsonPath('data.ranges.1.from_amount', 1201);
        $response->assertJsonPath('data.ranges.1.to_amount', 1500);
        $response->assertJsonPath('data.ranges.1.rate', 10);
    }

    public function test_rejects_ranges_with_gaps(): void
    {
        $admin = $this->superAdmin();

        // 1000 - 1200, then 1300 - 15000 (gap from 1201 to 1299)
        $response = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate_type' => 'range',
            'ranges' => [
                ['from_amount' => 1000, 'to_amount' => 1200, 'rate' => 5.00],
                ['from_amount' => 1300, 'to_amount' => 15000, 'rate' => 10.00],
            ],
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
        ])->assertStatus(422);

        $this->assertStringContainsString('Range gap detected', $response->json('message'));
    }

    public function test_rejects_ranges_with_overlaps(): void
    {
        $admin = $this->superAdmin();

        // 1000 - 1200, then 1150 - 1500 (overlap)
        $response = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate_type' => 'range',
            'ranges' => [
                ['from_amount' => 1000, 'to_amount' => 1200, 'rate' => 5.00],
                ['from_amount' => 1150, 'to_amount' => 1500, 'rate' => 10.00],
            ],
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
        ])->assertStatus(422);

        $this->assertStringContainsString('Range overlap detected', $response->json('message'));
    }

    public function test_calculation_applies_correct_rate_by_member_contribution_range(): void
    {
        $admin = $this->superAdmin();

        // Tier 1 (1000 - 1200): 5%
        // Tier 2 (1201 - 1500): 10%
        // Tier 3 (1501 and above): 15%
        $createResponse = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate_type' => 'range',
            'ranges' => [
                ['from_amount' => 1000, 'to_amount' => 1200, 'rate' => 5.00],
                ['from_amount' => 1201, 'to_amount' => 1500, 'rate' => 10.00],
                ['from_amount' => 1501, 'to_amount' => null, 'rate' => 15.00],
            ],
            'rounding' => 'kobo',
            'applies_to' => 'all',
            'proportional_basis' => true,
        ])->assertCreated();

        $configId = $createResponse->json('data.id');

        $memberTier1 = $this->createMemberWithSavings(2026, 1100); // 5% -> 55.00
        $memberTier2 = $this->createMemberWithSavings(2026, 1400); // 10% -> 140.00
        $memberTier3 = $this->createMemberWithSavings(2026, 2000); // 15% -> 300.00

        // Run calculation
        $this->actingAs($admin)
            ->postJson(self::INTEREST_URL . "/{$configId}/calculate")
            ->assertOk();

        $entriesResponse = $this->actingAs($admin)
            ->getJson(self::INTEREST_URL . "/{$configId}/entries")
            ->assertOk();

        $entries = collect($entriesResponse->json('data.entries'));

        $entry1 = $entries->firstWhere('member.id', $memberTier1->id);
        $this->assertEquals(5.00, $entry1['applied_rate']);
        $this->assertEquals(55.00, $entry1['interest_amount']);

        $entry2 = $entries->firstWhere('member.id', $memberTier2->id);
        $this->assertEquals(10.00, $entry2['applied_rate']);
        $this->assertEquals(140.00, $entry2['interest_amount']);

        $entry3 = $entries->firstWhere('member.id', $memberTier3->id);
        $this->assertEquals(15.00, $entry3['applied_rate']);
        $this->assertEquals(300.00, $entry3['interest_amount']);
    }

    public function test_config_exposes_current_stage_and_completed_stages_throughout_workflow(): void
    {
        $submitter = $this->superAdmin();
        $approver = $this->superAdmin();
        $this->createMemberWithSavings(2026, 20000);

        // 1. Created (draft, not calculated): current_stage = calculate
        $created = $this->actingAs($submitter)->postJson(self::INTEREST_URL, [
            'year' => 2026,
            'savings_start' => '2026-01-01',
            'savings_end' => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate' => 5.00,
            'rounding' => 'naira',
            'applies_to' => 'all',
            'proportional_basis' => true,
        ])->assertCreated()
            ->assertJsonPath('data.current_stage', 'calculate')
            ->assertJsonPath('data.completed_stages', ['configure'])
            ->assertJsonPath('data.stages.0.status', 'completed')
            ->assertJsonPath('data.stages.1.status', 'current')
            ->assertJsonPath('data.stages.2.status', 'pending');

        $configId = $created->json('data.id');

        // 2. Calculated: current_stage = submit
        $this->actingAs($submitter)
            ->postJson(self::INTEREST_URL."/{$configId}/calculate")
            ->assertOk()
            ->assertJsonPath('data.current_stage', 'submit')
            ->assertJsonPath('data.completed_stages', ['configure', 'calculate']);

        // 3. Submitted: current_stage = approve
        $this->actingAs($submitter)
            ->postJson(self::INTEREST_URL."/{$configId}/submit")
            ->assertOk()
            ->assertJsonPath('data.current_stage', 'approve')
            ->assertJsonPath('data.completed_stages', ['configure', 'calculate', 'submit'])
            ->assertJsonPath('data.stages.3.status', 'current');

        // 4. Approved by second admin: approval completed, payout batch NOT yet created so payout is current
        $this->actingAs($approver)
            ->postJson(self::INTEREST_URL."/{$configId}/approve")
            ->assertOk()
            ->assertJsonPath('data.current_stage', 'disburse')
            ->assertJsonPath('data.completed_stages', ['configure', 'calculate', 'submit', 'approve'])
            ->assertJsonPath('data.stages.4.status', 'current')
            ->assertJsonPath('data.wizard_stages.4.key', 'approval')
            ->assertJsonPath('data.wizard_stages.4.status', 'completed')
            ->assertJsonPath('data.wizard_stages.5.key', 'payout')
            ->assertJsonPath('data.wizard_stages.5.status', 'current')
            ->assertJsonPath('data.wizard_stages.6.key', 'notification')
            ->assertJsonPath('data.wizard_stages.6.status', 'pending');

        // 4b. Creating the payout batch marks Stage 6 (payout) as completed and Stage 7 (notification) as current
        $this->actingAs($submitter)
            ->postJson(self::INTEREST_URL."/{$configId}/payouts")
            ->assertCreated()
            ->assertJsonPath('data.batch.batch_code', 'PB-2026-12')
            ->assertJsonPath('data.batch.members_count', 1)
            ->assertJsonPath('data.config.wizard_stages.5.key', 'payout')
            ->assertJsonPath('data.config.wizard_stages.5.status', 'completed')
            ->assertJsonPath('data.config.wizard_stages.6.key', 'notification')
            ->assertJsonPath('data.config.wizard_stages.6.status', 'current');

        // 5. Completed: current_stage = completed, all 5 stages completed
        $config = InterestConfig::findOrFail($configId);
        $config->update(['status' => InterestConfigStatus::COMPLETED]);

        $this->actingAs($approver)
            ->getJson(self::INTEREST_URL."/{$configId}")
            ->assertOk()
            ->assertJsonPath('data.current_stage', 'completed')
            ->assertJsonPath('data.completed_stages', ['configure', 'calculate', 'submit', 'approve', 'disburse'])
            ->assertJsonPath('data.stages.4.status', 'completed')
            ->assertJsonCount(8, 'data.wizard_stages');
    }

    public function test_unauthenticated_and_unauthorized_access_to_interest_endpoints_are_blocked(): void
    {
        $adminWithoutPerm = User::factory()->staff()->create();
        $regularAdmin = User::factory()->staff()->create();
        $regularAdmin->givePermissionTo([Permissions::INTEREST_CONFIGURE, Permissions::INTEREST_APPROVE]);

        $superAdmin = $this->superAdmin();
        $member = $this->createMemberWithSavings(2026, 20000);
        $config = InterestConfig::create([
            'year'               => 2026,
            'savings_start'      => '2026-01-01',
            'savings_end'        => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate'               => 5.00,
            'rounding'           => 'naira',
            'applies_to'         => 'all',
            'proportional_basis' => true,
            'status'             => InterestConfigStatus::DRAFT,
            'created_by_id'      => $superAdmin->id,
        ]);

        // Unauthenticated -> 401
        $this->getJson(self::INTEREST_URL)->assertUnauthorized();
        $this->deleteJson(self::INTEREST_URL."/{$config->id}")->assertUnauthorized();
        $this->postJson(self::INTEREST_URL."/{$config->id}/calculate")->assertUnauthorized();
        $this->getJson(self::INTEREST_URL."/{$config->id}/entries")->assertUnauthorized();
        $this->get(self::INTEREST_URL."/{$config->id}/entries/export")->assertUnauthorized();
        $this->postJson(self::INTEREST_URL."/{$config->id}/notify")->assertUnauthorized();

        // Staff without permissions -> 403
        $this->actingAs($adminWithoutPerm)->getJson(self::INTEREST_URL)->assertForbidden();
        $this->actingAs($adminWithoutPerm)->deleteJson(self::INTEREST_URL."/{$config->id}")->assertForbidden();
        $this->actingAs($adminWithoutPerm)->postJson(self::INTEREST_URL."/{$config->id}/calculate")->assertForbidden();
        $this->actingAs($adminWithoutPerm)->getJson(self::INTEREST_URL."/{$config->id}/entries")->assertForbidden();

        // Non-super-admin cannot grant exception -> 403
        $entry = $config->entries()->create([
            'member_id'           => $member->id,
            'total_contributions' => '20000.00',
            'share_percent'       => '0.0000',
            'applied_rate'        => '5.00',
            'interest_amount'     => '0.00',
            'status'              => InterestEntryStatus::FORFEITED,
            'forfeiture_type'     => 'missed',
            'forfeiture_reason'   => 'Missed August',
        ]);

        $this->actingAs($regularAdmin)
            ->postJson(self::INTEREST_URL."/{$config->id}/entries/{$entry->id}/exception")
            ->assertForbidden();
    }

    public function test_calculation_computes_eligible_only_pool_share_late_vs_missed_and_export(): void
    {
        $admin = $this->superAdmin();

        // Eligible member 1: ₦235,000 across Jan + Feb
        $eligible1 = User::factory()->member()->create(['first_name' => 'Funmilayo', 'last_name' => 'Adebayo']);
        $m1Jan = SavingsMonth::create(['member_id' => $eligible1->id, 'year' => 2026, 'month' => 1, 'status' => SavingsMonthStatus::LOCKED, 'target_amount' => 100000]);
        SavingsContribution::create(['savings_month_id' => $m1Jan->id, 'member_id' => $eligible1->id, 'reference' => 'REF-E1-1', 'channel' => 'card', 'amount' => 235000, 'platform_charge' => 0, 'net_amount' => 235000, 'status' => SavingsContributionStatus::CONFIRMED, 'confirmed_at' => '2026-02-04 10:00:00']);

        // Eligible member 2: ₦450,000
        $eligible2 = User::factory()->member()->create(['first_name' => 'Chidi', 'last_name' => 'Eze']);
        $m2Jan = SavingsMonth::create(['member_id' => $eligible2->id, 'year' => 2026, 'month' => 1, 'status' => SavingsMonthStatus::LOCKED, 'target_amount' => 100000]);
        SavingsContribution::create(['savings_month_id' => $m2Jan->id, 'member_id' => $eligible2->id, 'reference' => 'REF-E2-1', 'channel' => 'card', 'amount' => 450000, 'platform_charge' => 0, 'net_amount' => 450000, 'status' => SavingsContributionStatus::CONFIRMED, 'confirmed_at' => '2026-02-05 23:00:00']);

        // Missed member: saved Jan (50,000), missed Aug (defaulted, 0), saved Sep (55,000) -> total 105,000 must NOT be cut off
        $missedMember = User::factory()->member()->create(['first_name' => 'Emeka', 'last_name' => 'Nwosu']);
        $mmJan = SavingsMonth::create(['member_id' => $missedMember->id, 'year' => 2026, 'month' => 1, 'status' => SavingsMonthStatus::LOCKED, 'target_amount' => 50000]);
        SavingsContribution::create(['savings_month_id' => $mmJan->id, 'member_id' => $missedMember->id, 'reference' => 'REF-MM-1', 'channel' => 'card', 'amount' => 50000, 'platform_charge' => 0, 'net_amount' => 50000, 'status' => SavingsContributionStatus::CONFIRMED, 'confirmed_at' => '2026-02-01 10:00:00']);
        SavingsMonth::create(['member_id' => $missedMember->id, 'year' => 2026, 'month' => 8, 'status' => SavingsMonthStatus::DEFAULTED, 'target_amount' => 50000]);
        $mmSep = SavingsMonth::create(['member_id' => $missedMember->id, 'year' => 2026, 'month' => 9, 'status' => SavingsMonthStatus::LOCKED, 'target_amount' => 55000]);
        SavingsContribution::create(['savings_month_id' => $mmSep->id, 'member_id' => $missedMember->id, 'reference' => 'REF-MM-9', 'channel' => 'card', 'amount' => 55000, 'platform_charge' => 0, 'net_amount' => 55000, 'status' => SavingsContributionStatus::CONFIRMED, 'confirmed_at' => '2026-10-01 10:00:00']);

        // Late member: paid July on Aug 6th (after the 5th)
        $lateMember = User::factory()->member()->create(['first_name' => 'Kunle', 'last_name' => 'Ojo']);
        $lmJun = SavingsMonth::create(['member_id' => $lateMember->id, 'year' => 2026, 'month' => 6, 'status' => SavingsMonthStatus::LOCKED, 'target_amount' => 30000]);
        SavingsContribution::create(['savings_month_id' => $lmJun->id, 'member_id' => $lateMember->id, 'reference' => 'REF-LM-6', 'channel' => 'card', 'amount' => 30000, 'platform_charge' => 0, 'net_amount' => 30000, 'status' => SavingsContributionStatus::CONFIRMED, 'confirmed_at' => '2026-06-10 09:00:00']);
        $lmJul = SavingsMonth::create(['member_id' => $lateMember->id, 'year' => 2026, 'month' => 7, 'status' => SavingsMonthStatus::LOCKED, 'target_amount' => 80000]);
        SavingsContribution::create(['savings_month_id' => $lmJul->id, 'member_id' => $lateMember->id, 'reference' => 'REF-LM-7', 'channel' => 'card', 'amount' => 50000, 'platform_charge' => 0, 'net_amount' => 50000, 'status' => SavingsContributionStatus::CONFIRMED, 'confirmed_at' => '2026-08-06 09:00:00']);

        $configId = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year'               => 2026,
            'savings_start'      => '2026-01-01',
            'savings_end'        => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate'               => 1.00,
            'rounding'           => 'nearest_naira',
            'applies_to'         => 'all',
            'proportional_basis' => true,
        ])->assertCreated()->json('data.id');

        // Calculate summary must include eligible_contributions and late/missed breakdown
        $calc = $this->actingAs($admin)->postJson(self::INTEREST_URL."/{$configId}/calculate")->assertOk();
        $calc->assertJsonPath('data.eligible', 2)
            ->assertJsonPath('data.forfeited', 2)
            ->assertJsonPath('data.late_forfeited', 1)
            ->assertJsonPath('data.missed_forfeited', 1)
            ->assertJsonPath('data.eligible_contributions', 685000)
            ->assertJsonPath('data.total_interest', 6850);

        // Entries endpoint returns unified summary, 3-decimal eligible-only share_percent, and pagination meta
        $entriesResp = $this->actingAs($admin)
            ->getJson(self::INTEREST_URL."/{$configId}/entries?per_page=10")
            ->assertOk()
            ->assertJsonPath('data.summary.eligible', 2)
            ->assertJsonPath('data.summary.late_forfeited', 1)
            ->assertJsonPath('data.summary.missed_forfeited', 1)
            ->assertJsonPath('data.summary.eligible_contributions', 685000)
            ->assertJsonPath('data.summary.rate', 1)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 10);

        $entries = collect($entriesResp->json('data.entries'));
        $funmi = $entries->firstWhere('member.id', $eligible1->id);
        $this->assertEquals(round(235000 / 685000 * 100, 3), $funmi['share_percent']);
        $this->assertEquals(2350, $funmi['interest_amount']);

        $emeka = $entries->firstWhere('member.id', $missedMember->id);
        $this->assertEquals(105000, $emeka['total_contributions']);
        $this->assertNull($emeka['share_percent']);
        $this->assertSame('missed', $emeka['forfeiture_type']);
        $this->assertSame('Missed August', $emeka['forfeiture_reason']);

        $kunle = $entries->firstWhere('member.id', $lateMember->id);
        $this->assertNull($kunle['share_percent']);
        $this->assertSame('late', $kunle['forfeiture_type']);
        $this->assertSame('Paid July after the 5th', $kunle['forfeiture_reason']);

        // Search & status filters (late / search)
        $this->actingAs($admin)
            ->getJson(self::INTEREST_URL."/{$configId}/entries?status=late")
            ->assertOk()
            ->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.member.id', $lateMember->id);

        $this->actingAs($admin)
            ->getJson(self::INTEREST_URL."/{$configId}/entries?search=Funmilayo")
            ->assertOk()
            ->assertJsonCount(1, 'data.entries')
            ->assertJsonPath('data.entries.0.member.id', $eligible1->id);

        // CSV Export
        $exportResp = $this->actingAs($admin)
            ->get(self::INTEREST_URL."/{$configId}/entries/export")
            ->assertOk();
        $this->assertStringContainsString('text/csv', (string) $exportResp->headers->get('Content-Type'));
        $csvContent = $exportResp->streamedContent();
        $this->assertStringContainsString('Funmilayo Adebayo', $csvContent);
        $this->assertStringContainsString('Paid July after the 5th', $csvContent);

        // Super-admin grants exception -> recalculates pool shares & summary
        $this->actingAs($admin)
            ->postJson(self::INTEREST_URL."/{$configId}/entries/{$kunle['id']}/exception")
            ->assertOk()
            ->assertJsonPath('data.entry.status', 'exception')
            ->assertJsonPath('data.entry.interest_amount', 800)
            ->assertJsonPath('data.summary.eligible', 3)
            ->assertJsonPath('data.summary.forfeited', 1)
            ->assertJsonPath('data.summary.late_forfeited', 0)
            ->assertJsonPath('data.summary.missed_forfeited', 1)
            ->assertJsonPath('data.summary.eligible_contributions', 765000)
            ->assertJsonPath('data.summary.total_interest', 7650);
    }

    public function test_index_is_paginated_and_stage_7_notify_sends_member_notifications(): void
    {
        $submitter = $this->superAdmin();
        $approver = $this->superAdmin();

        $eligible = $this->createMemberWithSavings(2026, 100000);
        $forfeited = User::factory()->member()->create();
        SavingsMonth::create(['member_id' => $forfeited->id, 'year' => 2026, 'month' => 8, 'status' => SavingsMonthStatus::DEFAULTED, 'target_amount' => 10000]);

        $configId = $this->actingAs($submitter)->postJson(self::INTEREST_URL, [
            'year'               => 2026,
            'savings_start'      => '2026-01-01',
            'savings_end'        => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate'               => 10.00,
            'rounding'           => 'naira',
            'applies_to'         => 'all',
            'proportional_basis' => true,
        ])->assertCreated()->json('data.id');

        // Paginated index endpoint before calculation -> metrics are null
        $this->actingAs($submitter)
            ->getJson(self::INTEREST_URL.'?year=2026&per_page=5')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.eligible_members', null)
            ->assertJsonPath('data.0.total_interest', null)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 5);

        $this->actingAs($submitter)->postJson(self::INTEREST_URL."/{$configId}/calculate")->assertOk();

        // After calculation, index & show include eligible_members, forfeited_members, eligible_contributions, and total_interest
        $this->actingAs($submitter)
            ->getJson(self::INTEREST_URL.'?year=2026&per_page=5')
            ->assertOk()
            ->assertJsonPath('data.0.eligible_members', 1)
            ->assertJsonPath('data.0.forfeited_members', 1)
            ->assertJsonPath('data.0.eligible_contributions', 100000)
            ->assertJsonPath('data.0.total_interest', 10000);
        $this->actingAs($submitter)->postJson(self::INTEREST_URL."/{$configId}/submit", ['note' => 'Ready'])->assertOk();
        $this->actingAs($approver)->postJson(self::INTEREST_URL."/{$configId}/approve")->assertOk();

        Mail::fake();

        // Stage 7 notification (default channels include both in_app and email)
        $this->actingAs($submitter)
            ->postJson(self::INTEREST_URL."/{$configId}/notify")
            ->assertOk()
            ->assertJsonPath('data.eligible_notified', 1)
            ->assertJsonPath('data.forfeited_notified', 1);

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id'  => $eligible->id,
            'category' => 'interest',
            'title'    => '2026 interest approved',
        ]);

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id'  => $forfeited->id,
            'category' => 'interest',
            'title'    => '2026 interest update',
        ]);

        Mail::assertSent(SystemNotificationMail::class, 2);
        Mail::assertNothingQueued();
        Mail::assertSent(SystemNotificationMail::class, function (SystemNotificationMail $mail) use ($eligible): bool {
            return $mail->hasTo($eligible->email) && $mail->heading === '2026 interest approved';
        });
        Mail::assertSent(SystemNotificationMail::class, function (SystemNotificationMail $mail) use ($forfeited): bool {
            return $mail->hasTo($forfeited->email) && $mail->heading === '2026 interest update';
        });

        // Renders cleanly with the branded layout
        $rendered = (new SystemNotificationMail(
            recipientName: $eligible->first_name,
            subjectLine: '2026 interest approved — Iconic Wealth Hub',
            heading: '2026 interest approved',
            bodyMessage: 'Your 2026 interest has been approved.',
            details: ['Savings Year' => '2026', 'Interest' => '₦10,000'],
        ))->render();

        $this->assertStringContainsString('2026 interest approved', $rendered);
        $this->assertStringContainsString('₦10,000', $rendered);

        // In production environment, emails are queued instead of sent synchronously
        Mail::fake();
        $originalEnv = app()->environment();
        app()->detectEnvironment(fn (): string => 'production');
        try {
            app(\App\Services\InAppNotifier::class)->notify(
                recipient: $eligible,
                event: 'test_event',
                category: 'interest',
                title: 'Production queued test',
                message: 'Should queue in production.',
            );
            Mail::assertQueued(SystemNotificationMail::class, 1);
            Mail::assertNothingSent();
        } finally {
            app()->detectEnvironment(fn (): string => (string) $originalEnv);
        }

        // Respects NotificationSetting email=false toggle on fresh config
        NotificationSetting::initializeDefaults();
        NotificationSetting::where('event', NotificationEvent::YEAR_END_ANNOUNCEMENT->value)
            ->update(['email' => false]);

        $this->assertFalse(app(\App\Services\InAppNotifier::class)->isEmailEnabled(NotificationEvent::YEAR_END_ANNOUNCEMENT));
    }

    public function test_can_delete_interest_config_in_any_status_including_with_payouts_and_blocks_unauthorized(): void
    {
        $admin = $this->superAdmin();
        $approver = $this->superAdmin();
        $staffWithoutPerm = User::factory()->staff()->create();
        $member = $this->createMemberWithSavings(2026, 25000);

        $createResp = $this->actingAs($admin)->postJson(self::INTEREST_URL, [
            'year'               => 2026,
            'savings_start'      => '2026-01-01',
            'savings_end'        => '2026-11-30',
            'contribution_close' => '2026-12-05',
            'rate_type'          => 'range',
            'ranges'             => [
                ['from_amount' => 0, 'to_amount' => 50000, 'rate' => 5.00],
            ],
            'rounding'           => 'naira',
            'applies_to'         => 'selected',
            'member_ids'         => [$member->id],
            'proportional_basis' => true,
        ])->assertCreated();

        $configId = $createResp->json('data.id');
        $this->actingAs($admin)->postJson(self::INTEREST_URL."/{$configId}/calculate")->assertOk();
        $this->actingAs($admin)->postJson(self::INTEREST_URL."/{$configId}/submit")->assertOk();
        $this->actingAs($approver)->postJson(self::INTEREST_URL."/{$configId}/approve")->assertOk();
        $this->actingAs($admin)->postJson(self::INTEREST_URL."/{$configId}/payouts")->assertCreated();
        $this->actingAs($admin)->postJson(self::INTEREST_URL."/{$configId}/payouts/disburse")->assertOk();

        // Unauthorized -> 403
        $this->actingAs($staffWithoutPerm)->deleteJson(self::INTEREST_URL."/{$configId}")->assertForbidden();

        // Deleting config in disbursing status (with existing payouts) succeeds and cleans up all child rows
        $this->actingAs($admin)
            ->deleteJson(self::INTEREST_URL."/{$configId}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('interest_configs', ['id' => $configId]);
        $this->assertDatabaseMissing('interest_payouts', ['interest_config_id' => $configId]);
        $this->assertDatabaseMissing('interest_entries', ['interest_config_id' => $configId]);
        $this->assertDatabaseMissing('interest_config_ranges', ['interest_config_id' => $configId]);
        $this->assertDatabaseMissing('interest_config_members', ['interest_config_id' => $configId]);
        $this->assertDatabaseHas('audit_logs', [
            'action'       => 'interest.config.deleted',
            'auditable_id' => $configId,
        ]);
    }
}
