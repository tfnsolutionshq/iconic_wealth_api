<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Models\InterestConfig;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SavingsCycleTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX_URL = '/api/v1/admin/savings-cycles';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staffWithRole(string $role): User
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles([$role]);

        return $staff;
    }

    private function member(): User
    {
        $member = User::factory()->member()->create(['status' => 'active']);
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function authed(User $user): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($user));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'year'                        => 2027,
            'minimum_per_payment'         => 10000,
            'platform_charge_per_payment' => 100,
            'mid_year_cutoff_month'       => 'September',
            'payout_date'                 => '2027-12-14',
        ], $overrides);
    }

    // -------------------------------------------------------------------------
    // Access control
    // -------------------------------------------------------------------------

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson(self::INDEX_URL, $this->payload())->assertStatus(401);
        $this->getJson(self::INDEX_URL)->assertStatus(401);
    }

    public function test_member_cannot_create_savings_cycle(): void
    {
        $this->authed($this->member())
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertStatus(403);
    }

    public function test_member_without_staff_role_cannot_create_cycle(): void
    {
        // A plain member has savings-settings:view but NOT savings-settings:request-change
        $member = User::factory()->member()->create(['status' => 'active']);
        $member->assignRole(Roles::MEMBER);

        $this->authed($member)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertStatus(403);
    }

    // -------------------------------------------------------------------------
    // Create
    // -------------------------------------------------------------------------

    public function test_super_admin_can_create_a_savings_cycle(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk()
            ->assertJsonPath('data.year', 2027)
            ->assertJsonPath('data.minimum_per_payment', '10000.00')
            ->assertJsonPath('data.platform_charge_per_payment', '100.00')
            ->assertJsonPath('data.mid_year_cutoff_month', 'September')
            ->assertJsonPath('data.payout_date', '2027-12-14');

        $this->assertDatabaseHas('savings_cycles', [
            'year'        => 2027,
            'payout_date' => '2027-12-14',
        ]);
    }

    public function test_lock_day_defaults_to_the_fifth_and_can_be_set(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk()
            ->assertJsonPath('data.lock_day', 5);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['lock_day' => 10]))
            ->assertOk()
            ->assertJsonPath('data.lock_day', 10);

        // Saving without it keeps the chosen day
        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk()
            ->assertJsonPath('data.lock_day', 10);
    }

    public function test_lock_day_must_exist_in_every_month(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        foreach ([0, 29, 'fifth'] as $invalid) {
            $this->authed($superAdmin)
                ->postJson(self::INDEX_URL, $this->payload(['lock_day' => $invalid]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('lock_day');
        }
    }

    public function test_interest_default_limit_is_kept_when_omitted_and_cleared_with_null(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        foreach ([
            [[], null],
            [['interest_default_limit' => 3], 3],
            [[], 3],
            [['interest_default_limit' => null], null],
            [['interest_default_limit' => 2], 2],
            // 0 is read as "no limit"
            [['interest_default_limit' => 0], null],
            [['interest_default_limit' => 2], 2],
            [['interest_default_limit' => '0'], null],
        ] as [$overrides, $expected]) {
            $this->authed($superAdmin)
                ->postJson(self::INDEX_URL, $this->payload($overrides))
                ->assertOk()
                ->assertJsonPath('data.interest_default_limit', $expected);
        }
    }

    public function test_interest_default_limit_must_be_a_number_of_saving_months(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        foreach ([-1, 12, 'two'] as $invalid) {
            $this->authed($superAdmin)
                ->postJson(self::INDEX_URL, $this->payload(['interest_default_limit' => $invalid]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('interest_default_limit');
        }
    }

    public function test_changing_the_limit_drops_a_draft_calculation_but_not_a_submitted_one(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);
        $config = InterestConfig::query()->create([
            'year' => 2027,
            'savings_start' => '2027-01-01',
            'savings_end' => '2027-11-30',
            'contribution_close' => '2027-12-05',
            'rate' => '10.00',
            'status' => InterestConfigStatus::DRAFT,
            'created_by_id' => $superAdmin->id,
            'calculation_run_at' => now(),
        ]);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['interest_default_limit' => 2]))
            ->assertOk();

        $this->assertNull($config->fresh()->calculation_run_at);

        $config->update(['status' => InterestConfigStatus::SUBMITTED]);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['interest_default_limit' => 4]))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(2, SavingsCycle::forYear(2027)->interest_default_limit);

        // Other cycle settings can still be saved
        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['interest_default_limit' => 2, 'lock_day' => 8]))
            ->assertOk();
    }

    public function test_interest_day_counts_default_to_30_and_365_and_can_be_changed(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        foreach ([
            [[], 30, 365],
            [['interest_days_per_month' => 31, 'interest_days_per_year' => 360], 31, 360],
            [[], 31, 360],
            [['interest_days_per_month' => null, 'interest_days_per_year' => null], 30, 365],
        ] as [$overrides, $perMonth, $perYear]) {
            $this->authed($superAdmin)
                ->postJson(self::INDEX_URL, $this->payload($overrides))
                ->assertOk()
                ->assertJsonPath('data.interest_days_per_month', $perMonth)
                ->assertJsonPath('data.interest_days_per_year', $perYear);
        }
    }

    public function test_interest_day_counts_are_restricted_to_realistic_values(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['interest_days_per_month' => 3, 'interest_days_per_year' => 36]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['interest_days_per_month', 'interest_days_per_year']);
    }

    public function test_last_interest_month_defaults_to_october_and_can_be_changed(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        foreach ([
            [[], 10],
            [['interest_last_month' => 9], 9],
            [[], 9],
            [['interest_last_month' => null], 10],
        ] as [$overrides, $expected]) {
            $this->authed($superAdmin)
                ->postJson(self::INDEX_URL, $this->payload($overrides))
                ->assertOk()
                ->assertJsonPath('data.interest_last_month', $expected);
        }

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['interest_last_month' => 12]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('interest_last_month');
    }

    public function test_admin_can_create_a_savings_cycle(): void
    {
        $admin = $this->staffWithRole(Roles::ADMIN);

        $this->authed($admin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk()
            ->assertJsonPath('data.year', 2027);
    }

    public function test_cycle_id_is_a_valid_uuid(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $id = $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->json('data.id');

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            (string) $id
        );
    }

    // -------------------------------------------------------------------------
    // Upsert
    // -------------------------------------------------------------------------

    public function test_posting_same_year_updates_existing_cycle(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $id = $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->json('data.id');

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['minimum_per_payment' => 15000]))
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.minimum_per_payment', '15000.00');

        $this->assertDatabaseCount('savings_cycles', 1);
    }

    // -------------------------------------------------------------------------
    // Validation
    // -------------------------------------------------------------------------

    public function test_validation_rejects_invalid_month(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['mid_year_cutoff_month' => 'Smarch']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('mid_year_cutoff_month');
    }

    public function test_validation_rejects_negative_minimum(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['minimum_per_payment' => -100]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('minimum_per_payment');
    }

    public function test_validation_rejects_invalid_date(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['payout_date' => 'not-a-date']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('payout_date');
    }

    public function test_month_name_is_case_insensitive(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['mid_year_cutoff_month' => 'september']))
            ->assertOk()
            ->assertJsonPath('data.mid_year_cutoff_month', 'September');
    }

    // -------------------------------------------------------------------------
    // Audit log
    // -------------------------------------------------------------------------

    public function test_creating_a_cycle_writes_an_audit_log(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action'   => 'savings-cycle.created',
        ]);
    }

    public function test_updating_a_cycle_writes_an_audit_log(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)->postJson(self::INDEX_URL, $this->payload())->assertOk();

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['minimum_per_payment' => 20000]))
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action'   => 'savings-cycle.updated',
        ]);
    }

    // -------------------------------------------------------------------------
    // Member auto-assignment
    // -------------------------------------------------------------------------

    public function test_active_members_with_no_cycle_are_auto_assigned_on_cycle_create(): void
    {
        $memberA = $this->member();
        $memberB = $this->member();

        $this->assertNull($memberA->fresh()->savings_cycle_id);

        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        $cycle = SavingsCycle::forYear(2027);

        $this->assertSame($cycle->id, $memberA->fresh()->savings_cycle_id);
        $this->assertSame($cycle->id, $memberB->fresh()->savings_cycle_id);
    }

    public function test_member_already_on_a_cycle_is_not_reassigned(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['year' => 2026, 'payout_date' => '2026-12-14']))
            ->assertOk();

        $cycle2026 = SavingsCycle::forYear(2026);
        $member = $this->member();
        $member->forceFill(['savings_cycle_id' => $cycle2026->id])->save();

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        $this->assertSame($cycle2026->id, $member->fresh()->savings_cycle_id);
    }

    // -------------------------------------------------------------------------
    // Payout date notification
    // -------------------------------------------------------------------------

    public function test_members_are_notified_when_payout_date_is_set(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);
        $memberA    = $this->member();
        $memberB    = $this->member();

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $memberA->id,
            'event'   => 'payout_ready',
        ]);

        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $memberB->id,
            'event'   => 'payout_ready',
        ]);
    }

    public function test_members_are_notified_again_when_payout_date_changes(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);
        $member     = $this->member();

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['payout_date' => '2027-12-10']))
            ->assertOk();

        $this->assertDatabaseCount('in_app_notifications', 2);
    }

    public function test_no_notification_sent_when_payout_date_unchanged(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);
        $member     = $this->member();

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        // Change minimum only — payout date same
        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload(['minimum_per_payment' => 15000]))
            ->assertOk();

        $this->assertDatabaseCount('in_app_notifications', 1);
    }

    // -------------------------------------------------------------------------
    // List & show
    // -------------------------------------------------------------------------

    public function test_staff_can_list_savings_cycles(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)->postJson(self::INDEX_URL, $this->payload(['year' => 2026, 'payout_date' => '2026-12-14']))->assertOk();
        $this->authed($superAdmin)->postJson(self::INDEX_URL, $this->payload())->assertOk();

        $this->authed($superAdmin)
            ->getJson(self::INDEX_URL)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.year', 2027);
    }

    public function test_staff_can_show_a_single_cycle(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $id = $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->json('data.id');

        $this->authed($superAdmin)
            ->getJson(self::INDEX_URL.'/'.$id)
            ->assertOk()
            ->assertJsonPath('data.year', 2027);
    }

    // -------------------------------------------------------------------------
    // Member approval cycle assignment
    // -------------------------------------------------------------------------

    public function test_member_approved_before_cutoff_is_assigned_to_current_cycle(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)
            ->postJson(self::INDEX_URL, $this->payload())
            ->assertOk();

        $cycle = SavingsCycle::forYear(2027);

        // Registered in June (before September cutoff)
        $pending = User::factory()->member()->create([
            'status'     => 'pending_approval',
            'created_at' => '2027-06-01',
        ]);
        $pending->assignRole(Roles::MEMBER);

        Carbon::setTestNow('2027-10-15'); // approval happens in October — irrelevant now

        $this->authed($superAdmin)
            ->postJson("/api/v1/admin/members/{$pending->id}/approve")
            ->assertOk();

        $this->assertSame($cycle->id, $pending->fresh()->savings_cycle_id);
    }

    public function test_member_approved_after_cutoff_is_assigned_to_next_cycle(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)->postJson(self::INDEX_URL, $this->payload())->assertOk();
        $this->authed($superAdmin)->postJson(self::INDEX_URL, $this->payload(['year' => 2028, 'payout_date' => '2028-12-14']))->assertOk();

        $cycle2028 = SavingsCycle::forYear(2028);

        // Registered in October (after September cutoff)
        $pending = User::factory()->member()->create([
            'status'     => 'pending_approval',
            'created_at' => '2027-10-15',
        ]);
        $pending->assignRole(Roles::MEMBER);

        $this->authed($superAdmin)
            ->postJson("/api/v1/admin/members/{$pending->id}/approve")
            ->assertOk();

        $this->assertSame($cycle2028->id, $pending->fresh()->savings_cycle_id);
    }

    public function test_member_approved_after_cutoff_with_no_next_cycle_has_null_cycle(): void
    {
        $superAdmin = $this->staffWithRole(Roles::SUPER_ADMIN);

        $this->authed($superAdmin)->postJson(self::INDEX_URL, $this->payload())->assertOk();

        // Registered in October (after September cutoff), no 2028 cycle exists
        $pending = User::factory()->member()->create([
            'status'     => 'pending_approval',
            'created_at' => '2027-10-15',
        ]);
        $pending->assignRole(Roles::MEMBER);

        $this->authed($superAdmin)
            ->postJson("/api/v1/admin/members/{$pending->id}/approve")
            ->assertOk();

        $this->assertNull($pending->fresh()->savings_cycle_id);
    }
}
