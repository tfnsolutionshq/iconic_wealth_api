<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\SavingsSettingChangeStatus;
use App\Models\SavingsSetting;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SavingsSettingChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX_URL = '/api/v1/admin/savings-settings/change-requests';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);
    }

    /**
     * @param  list<string>  $roles
     */
    private function staffWithRoles(array $roles): User
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles($roles);

        return $staff;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function submit(User $actor, array $payload, string $url = self::INDEX_URL): TestResponse
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($actor))
            ->postJson($url, $payload);
    }

    private function getWithAuth(User $actor, string $url = self::INDEX_URL): TestResponse
    {
        Auth::forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($actor))
            ->getJson($url);
    }

    private function settingValue(string $rule): ?string
    {
        return SavingsSetting::query()->where('rule', $rule)->first()?->value;
    }

    public function test_admin_change_request_is_queued_for_super_admin_approval(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);

        $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum to match inflation.',
        ])
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', SavingsSettingChangeStatus::PENDING->value)
            ->assertJsonPath('data.proposed_value', '15000.00')
            ->assertJsonPath('data.current_value', '10000.00')
            ->assertJsonPath('data.reviewed_by', null);

        $this->assertSame('10000.00', $this->settingValue('minimum_per_payment'));

        $this->assertDatabaseHas('savings_setting_change_requests', [
            'rule' => 'minimum_per_payment',
            'status' => 'pending',
            'proposed_value' => '15000.00',
            'requested_by_id' => $admin->id,
            'reviewed_by_id' => null,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'savings-setting.change-requested',
        ]);
    }

    public function test_change_request_id_is_a_valid_uuid(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);

        $id = (string) $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->json('data.id');

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $id
        );
    }

    public function test_finance_and_support_can_request_changes(): void
    {
        $finance = $this->staffWithRoles([Roles::FINANCE]);
        $support = $this->staffWithRoles([Roles::SUPPORT]);

        $this->submit($finance, [
            'rule' => 'platform_charge_per_payment',
            'proposed_value' => '150',
            'reason' => 'Adjust the platform charge.',
        ])->assertStatus(202);

        $this->submit($support, [
            'rule' => 'payout_date',
            'proposed_value' => '2027-11-30',
            'reason' => 'Move the payout earlier.',
        ])->assertStatus(202);
    }

    public function test_only_one_pending_request_per_rule_is_allowed(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);

        $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->assertStatus(202);

        $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '16000',
            'reason' => 'Raise it even further.',
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'pending_change_request_exists');
    }

    public function test_super_admin_change_applies_immediately_and_is_recorded_as_approved(): void
    {
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->submit($superAdmin, [
            'rule' => 'payout_date',
            'proposed_value' => '14 dec 2027',
            'reason' => 'Confirm the cycle payout date.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', SavingsSettingChangeStatus::APPROVED->value)
            ->assertJsonPath('data.proposed_value', '2027-12-14')
            ->assertJsonPath('data.reviewed_by.id', $superAdmin->id);

        $this->assertSame('2027-12-14', $this->settingValue('payout_date'));

        $this->assertDatabaseHas('savings_setting_change_requests', [
            'rule' => 'payout_date',
            'status' => 'approved',
            'requested_by_id' => $superAdmin->id,
            'reviewed_by_id' => $superAdmin->id,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'savings-setting.updated',
        ]);
    }

    public function test_super_admin_can_approve_a_pending_request(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $id = (string) $this->submit($admin, [
            'rule' => 'mid_year_joining_cutoff',
            'proposed_value' => 'october',
            'reason' => 'Allow later joiners to save.',
        ])->assertStatus(202)->json('data.id');

        $this->submit($superAdmin, [], self::INDEX_URL."/{$id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', SavingsSettingChangeStatus::APPROVED->value)
            ->assertJsonPath('data.reviewed_by.id', $superAdmin->id);

        $this->assertSame('October', $this->settingValue('mid_year_joining_cutoff'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'savings-setting.change-approved',
        ]);
    }

    public function test_approving_an_already_reviewed_request_returns_conflict(): void
    {
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $id = (string) $this->submit($superAdmin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->assertOk()->json('data.id');

        $this->submit($superAdmin, [], self::INDEX_URL."/{$id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'change_request_not_pending');
    }

    public function test_staff_without_approval_permission_cannot_approve(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $reviewer = $this->staffWithRoles([Roles::ADMIN]);

        $id = (string) $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->assertStatus(202)->json('data.id');

        $this->submit($reviewer, [], self::INDEX_URL."/{$id}/approve")->assertStatus(403);
    }

    public function test_member_cannot_submit_a_change_request(): void
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        $this->submit($member, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])
            ->assertStatus(403)
            ->assertJsonPath('errors.code.0', 'staff_only');
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson(self::INDEX_URL, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->assertStatus(401);
    }

    public function test_super_admin_can_reject_a_pending_request(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $id = (string) $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->assertStatus(202)->json('data.id');

        $this->submit($superAdmin, ['reason' => 'Not the right time for this change.'], self::INDEX_URL."/{$id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', SavingsSettingChangeStatus::REJECTED->value)
            ->assertJsonPath('data.decision_reason', 'Not the right time for this change.');

        $this->assertSame('10000.00', $this->settingValue('minimum_per_payment'));

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $superAdmin->id,
            'action' => 'savings-setting.change-rejected',
        ]);
    }

    public function test_reject_requires_a_reason(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $id = (string) $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the minimum.',
        ])->assertStatus(202)->json('data.id');

        $this->submit($superAdmin, [], self::INDEX_URL."/{$id}/reject")
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');
    }

    public function test_change_request_validates_rule_and_value_by_type(): void
    {
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->submit($superAdmin, [
            'rule' => 'not_a_rule',
            'proposed_value' => '15000',
            'reason' => 'Valid reason here.',
        ])->assertStatus(422)->assertJsonValidationErrors('rule');

        $this->submit($superAdmin, [
            'rule' => 'mid_year_joining_cutoff',
            'proposed_value' => 'Smarch',
            'reason' => 'Valid reason here.',
        ])->assertStatus(422)->assertJsonValidationErrors('proposed_value');

        $this->submit($superAdmin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '-5',
            'reason' => 'Valid reason here.',
        ])->assertStatus(422)->assertJsonValidationErrors('proposed_value');
    }

    public function test_change_request_requires_a_reason(): void
    {
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->submit($superAdmin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_change_requests_list_is_paginated_filterable_and_searchable(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->submit($admin, [
            'rule' => 'minimum_per_payment',
            'proposed_value' => '15000',
            'reason' => 'Raise the floor amount.',
        ])->assertStatus(202);

        $this->submit($admin, [
            'rule' => 'payout_date',
            'proposed_value' => '2027-11-30',
            'reason' => 'Move the payout earlier.',
        ])->assertStatus(202);

        $this->submit($superAdmin, [
            'rule' => 'platform_charge_per_payment',
            'proposed_value' => '150',
            'reason' => 'Adjust the platform charge.',
        ])->assertOk();

        $this->getWithAuth($admin, self::INDEX_URL.'?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(2, 'data');

        $this->getWithAuth($admin, self::INDEX_URL.'?status=pending')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getWithAuth($admin, self::INDEX_URL.'?rule=payout_date')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->getWithAuth($admin, self::INDEX_URL.'?search=earlier')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_change_requests_list_is_restricted_to_staff(): void
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        $this->getWithAuth($member, self::INDEX_URL)
            ->assertStatus(403)
            ->assertJsonPath('errors.code.0', 'staff_only');
    }
}
