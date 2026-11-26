<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserSuspensionTest extends TestCase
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

    private function as(User $user): static
    {
        // Sanctum caches the resolved user on the guard; reset it so a test can switch actors.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('test', ['*'])->plainTextToken);
    }

    private function suspendUrl(User $user): string
    {
        return "/api/v1/admin/members/{$user->id}/suspend";
    }

    private function reinstateUrl(User $user): string
    {
        return "/api/v1/admin/members/{$user->id}/reinstate";
    }

    private function suspended(User $user): User
    {
        $user->forceFill([
            'status' => UserStatus::SUSPENDED,
            'suspended_at' => now(),
            'suspension_reason' => 'Policy breach',
        ])->save();

        return $user;
    }

    // ---- suspend: members ----

    public function test_admin_can_suspend_active_member(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = User::factory()->member()->create();
        $member->createToken('old');

        $response = $this->as($admin)
            ->postJson($this->suspendUrl($member), ['reason' => 'Fraud review'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', UserStatus::SUSPENDED->value)
            ->assertJsonPath('data.suspension_reason', 'Fraud review');

        $this->assertTrue(Str::isUuid($response->json('data.id')));

        $member->refresh();
        $this->assertSame(UserStatus::SUSPENDED, $member->status);
        $this->assertSame($admin->id, $member->suspended_by_id);
        $this->assertSame(0, $member->tokens()->count());

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'member.suspended',
            'auditable_id' => $member->id,
        ]);
    }

    // ---- suspend: staff ----

    public function test_admin_can_suspend_active_staff(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $support = $this->staffWithRoles([Roles::SUPPORT]);
        $support->createToken('old');

        $this->as($admin)
            ->postJson($this->suspendUrl($support), ['reason' => 'Left the company'])
            ->assertOk()
            ->assertJsonPath('data.status', UserStatus::SUSPENDED->value)
            ->assertJsonPath('data.suspension_reason', 'Left the company')
            ->assertJsonPath('data.roles.0', Roles::SUPPORT);

        $support->refresh();
        $this->assertSame(UserStatus::SUSPENDED, $support->status);
        $this->assertSame(0, $support->tokens()->count());

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'staff.suspended',
            'auditable_id' => $support->id,
        ]);
    }

    public function test_suspended_staff_cannot_use_existing_access(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $support = $this->staffWithRoles([Roles::SUPPORT]);
        $support->createToken('old');

        $this->as($admin)->postJson($this->suspendUrl($support), ['reason' => 'x'])->assertOk();

        $this->assertSame(0, $support->fresh()->tokens()->count());
    }

    public function test_staff_cannot_suspend_themselves(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);

        $this->as($admin)
            ->postJson($this->suspendUrl($admin), ['reason' => 'oops'])
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $this->assertSame(UserStatus::ACTIVE, $admin->fresh()->status);
    }

    public function test_only_super_admin_can_suspend_a_super_admin(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $superAdmin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->as($admin)
            ->postJson($this->suspendUrl($superAdmin), ['reason' => 'nope'])
            ->assertForbidden();

        $this->assertSame(UserStatus::ACTIVE, $superAdmin->fresh()->status);

        $otherSuper = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->as($otherSuper)
            ->postJson($this->suspendUrl($superAdmin), ['reason' => 'rotation'])
            ->assertOk();
    }

    public function test_only_active_accounts_can_be_suspended(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = $this->suspended(User::factory()->member()->create());

        $this->as($admin)
            ->postJson($this->suspendUrl($member), ['reason' => 'again'])
            ->assertStatus(409)
            ->assertJsonPath('success', false);
    }

    public function test_suspend_reason_is_optional(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = User::factory()->member()->create();

        $this->as($admin)
            ->postJson($this->suspendUrl($member), [])
            ->assertOk()
            ->assertJsonPath('data.status', UserStatus::SUSPENDED->value)
            ->assertJsonPath('data.suspension_reason', null);
    }

    public function test_reinstate_accepts_optional_reason(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = $this->suspended(User::factory()->member()->create());

        $this->as($admin)
            ->postJson($this->reinstateUrl($member), ['reason' => 'Cleared after review'])
            ->assertOk()
            ->assertJsonPath('data.status', UserStatus::ACTIVE->value);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'member.reinstated',
            'auditable_id' => $member->id,
        ]);
    }

    public function test_suspend_requires_authentication(): void
    {
        $member = User::factory()->member()->create();

        $this->postJson($this->suspendUrl($member), ['reason' => 'x'])->assertStatus(401);
    }

    public function test_suspending_member_requires_members_suspend_permission(): void
    {
        $support = $this->staffWithRoles([Roles::SUPPORT]);
        $member = User::factory()->member()->create();

        $this->as($support)
            ->postJson($this->suspendUrl($member), ['reason' => 'x'])
            ->assertForbidden();
    }

    public function test_suspending_staff_requires_staff_suspend_permission(): void
    {
        $finance = $this->staffWithRoles([Roles::FINANCE]);
        $support = $this->staffWithRoles([Roles::SUPPORT]);

        $this->as($finance)
            ->postJson($this->suspendUrl($support), ['reason' => 'x'])
            ->assertForbidden();
    }

    // ---- reinstate ----

    public function test_admin_can_reinstate_suspended_member(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = $this->suspended(User::factory()->member()->create());

        $this->as($admin)
            ->postJson($this->reinstateUrl($member))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', UserStatus::ACTIVE->value)
            ->assertJsonPath('data.suspended_at', null)
            ->assertJsonPath('data.suspension_reason', null);

        $member->refresh();
        $this->assertSame(UserStatus::ACTIVE, $member->status);
        $this->assertNull($member->suspended_by_id);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'member.reinstated',
            'auditable_id' => $member->id,
        ]);
    }

    public function test_admin_can_reinstate_suspended_staff(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $support = $this->suspended($this->staffWithRoles([Roles::SUPPORT]));

        $this->as($admin)
            ->postJson($this->reinstateUrl($support))
            ->assertOk()
            ->assertJsonPath('data.status', UserStatus::ACTIVE->value);

        $this->assertSame(UserStatus::ACTIVE, $support->fresh()->status);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'staff.reinstated',
            'auditable_id' => $support->id,
        ]);
    }

    public function test_only_suspended_accounts_can_be_reinstated(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $member = User::factory()->member()->create();

        $this->as($admin)
            ->postJson($this->reinstateUrl($member))
            ->assertStatus(409)
            ->assertJsonPath('success', false);
    }

    public function test_only_super_admin_can_reinstate_a_super_admin(): void
    {
        $admin = $this->staffWithRoles([Roles::ADMIN]);
        $superAdmin = $this->suspended($this->staffWithRoles([Roles::SUPER_ADMIN]));

        $this->as($admin)->postJson($this->reinstateUrl($superAdmin))->assertForbidden();

        $other = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $this->as($other)->postJson($this->reinstateUrl($superAdmin))->assertOk();
    }

    public function test_reinstate_requires_authentication(): void
    {
        $member = $this->suspended(User::factory()->member()->create());

        $this->postJson($this->reinstateUrl($member))->assertStatus(401);
    }

    public function test_reinstating_member_requires_members_reinstate_permission(): void
    {
        $support = $this->staffWithRoles([Roles::SUPPORT]);
        $member = $this->suspended(User::factory()->member()->create());

        $this->as($support)->postJson($this->reinstateUrl($member))->assertForbidden();
    }

    public function test_reinstating_staff_requires_staff_reinstate_permission(): void
    {
        $finance = $this->staffWithRoles([Roles::FINANCE]);
        $support = $this->suspended($this->staffWithRoles([Roles::SUPPORT]));

        $this->as($finance)->postJson($this->reinstateUrl($support))->assertForbidden();
    }

    public function test_staff_can_be_created_without_a_phone_number(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        $admin = $this->staffWithRoles([Roles::SUPER_ADMIN]);

        $response = $this->as($admin)
            ->postJson('/api/v1/admin/staff', [
                'full_name' => 'Ahmadu Bello',
                'email' => 'ahmadu.bello@example.com',
                'role' => Roles::SUPPORT,
            ])
            ->assertSuccessful()
            ->assertJsonPath('success', true);

        $this->assertTrue(Str::isUuid((string) $response->json('data.id')));
        $this->assertDatabaseHas('users', ['email' => 'ahmadu.bello@example.com', 'phone' => null]);
    }
}
