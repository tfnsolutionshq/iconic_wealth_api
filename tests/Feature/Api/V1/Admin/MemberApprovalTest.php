<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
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

    private function approveUrl(User $member): string
    {
        return "/api/v1/admin/members/{$member->id}/approve";
    }

    public function test_admin_can_approve_pending_member(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = User::factory()->member()->pendingApproval()->create(['member_id' => null]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson($this->approveUrl($member))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', UserStatus::ACTIVE->value);

        $member->refresh();
        $this->assertSame(UserStatus::ACTIVE, $member->status);
        $this->assertNotNull($member->member_id);
        $this->assertSame(6, strlen((string) $member->member_id));
        $this->assertSame($admin->id, $member->approved_by_id);
        $this->assertNotNull($member->approved_at);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'member.approved',
            'auditable_id' => $member->id,
        ]);
    }

    public function test_approval_preserves_existing_member_id(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = User::factory()->member()->pendingApproval()->create(['member_id' => 'AB12CD']);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson($this->approveUrl($member))
            ->assertOk();

        $this->assertSame('AB12CD', $member->refresh()->member_id);
    }

    public function test_approval_requires_authentication(): void
    {
        $member = User::factory()->member()->pendingApproval()->create();

        $this->postJson($this->approveUrl($member))->assertStatus(401);
    }

    public function test_unauthenticated_request_without_json_accept_header_returns_401(): void
    {
        $this->get('/api/v1/admin/members')
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_non_staff_member_cannot_approve(): void
    {
        $member = User::factory()->member()->create();
        $target = User::factory()->member()->pendingApproval()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->postJson($this->approveUrl($target))
            ->assertStatus(403)
            ->assertJsonPath('errors.code.0', 'staff_only');
    }

    public function test_staff_without_permission_cannot_approve(): void
    {
        $finance = $this->staffWithRoles([Roles::FINANCE]);
        $target = User::factory()->member()->pendingApproval()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($finance))
            ->postJson($this->approveUrl($target))
            ->assertStatus(403);
    }

    public function test_only_pending_members_can_be_approved(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = User::factory()->member()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson($this->approveUrl($member))
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'invalid_registration_step');
    }

    public function test_staff_account_cannot_be_approved_as_member(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $otherStaff = $this->staffWithRoles([Roles::SUPPORT]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson($this->approveUrl($otherStaff))
            ->assertStatus(404);
    }
}
