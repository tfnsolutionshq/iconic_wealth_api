<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        // 4. Approved by second admin: current_stage = disburse
        $this->actingAs($approver)
            ->postJson(self::INTEREST_URL."/{$configId}/approve")
            ->assertOk()
            ->assertJsonPath('data.current_stage', 'disburse')
            ->assertJsonPath('data.completed_stages', ['configure', 'calculate', 'submit', 'approve'])
            ->assertJsonPath('data.stages.4.status', 'current');

        // 5. Completed: current_stage = completed, all 5 stages completed
        $config = InterestConfig::findOrFail($configId);
        $config->update(['status' => InterestConfigStatus::COMPLETED]);

        $this->actingAs($approver)
            ->getJson(self::INTEREST_URL."/{$configId}")
            ->assertOk()
            ->assertJsonPath('data.current_stage', 'completed')
            ->assertJsonPath('data.completed_stages', ['configure', 'calculate', 'submit', 'approve', 'disburse'])
            ->assertJsonPath('data.stages.4.status', 'completed');
    }
}
