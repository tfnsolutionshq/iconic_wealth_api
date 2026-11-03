<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Roles;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function superAdmin(): User
    {
        $superAdmin = User::factory()->staff()->create([
            'first_name' => 'Adaeze',
            'last_name' => 'Okafor',
            'email' => 'adaeze@iconicwealthhub.com',
        ]);
        $superAdmin->syncRoles([Roles::SUPER_ADMIN]);

        return $superAdmin;
    }

    private function admin(): User
    {
        $admin = User::factory()->staff()->create([
            'first_name' => 'Chioma',
            'last_name' => 'Adeyemi',
        ]);
        $admin->syncRoles([Roles::ADMIN]);

        return $admin;
    }

    private function member(): User
    {
        $member = User::factory()->member()->create();
        $member->syncRoles([Roles::MEMBER]);

        return $member;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->getJson('/api/v1/admin/audit-logs')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_member_cannot_view_audit_logs(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($member))
            ->getJson('/api/v1/admin/audit-logs')
            ->assertForbidden();
    }

    public function test_non_super_admin_staff_cannot_view_audit_logs(): void
    {
        $admin = $this->admin();

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->getJson('/api/v1/admin/audit-logs')
            ->assertForbidden();
    }

    public function test_super_admin_can_view_audit_logs_with_sample_data_structure(): void
    {
        $superAdmin = $this->superAdmin();

        $actor = User::factory()->staff()->create([
            'first_name' => 'Adaeze',
            'last_name' => 'Okafor',
            'email' => 'adaeze.staff@example.com',
        ]);
        $actor->syncRoles([Roles::ADMIN]);

        // Sample 1: Viewed member record
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => 'member.viewed',
            'payload' => [
                'record' => 'IWH-00412',
                'change' => '—',
                'type' => 'access',
            ],
            'ip_address' => '192.168.1.1',
            'user_agent' => 'Mozilla/5.0 TestBrowser',
            'created_at' => Carbon::parse('2026-10-02 09:31:00'),
        ]);

        // Sample 2: Exported members list
        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'action' => 'members.exported',
            'payload' => [
                'record' => 'Members',
                'change' => 'CSV, 1,248 rows',
                'type' => 'access',
            ],
            'ip_address' => '192.168.1.1',
            'user_agent' => 'Mozilla/5.0 TestBrowser',
            'created_at' => Carbon::parse('2026-10-01 16:44:00'),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($superAdmin))
            ->getJson('/api/v1/admin/audit-logs')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Audit logs retrieved successfully.');

        $data = $response->json('data');
        $this->assertCount(2, $data);

        // Check Row 1 (most recent: 2 Oct 09:31)
        $row1 = $data[0];
        $this->assertTrue(Str::isUuid($row1['id']));
        $this->assertSame('2 Oct, 09:31', $row1['when']);
        $this->assertSame('Adaeze Okafor', $row1['who']['name']);
        $this->assertSame('Administrator', $row1['who']['role']);
        $this->assertSame(['admin'], $row1['who']['roles']);
        $this->assertSame('Viewed member record', $row1['action_label']);
        $this->assertSame('IWH-00412', $row1['record']);
        $this->assertSame('—', $row1['change']);
        $this->assertSame('access', $row1['type']);
        $this->assertSame('Access', $row1['type_label']);

        // Check Row 2 (1 Oct 16:44)
        $row2 = $data[1];
        $this->assertTrue(Str::isUuid($row2['id']));
        $this->assertSame('1 Oct, 16:44', $row2['when']);
        $this->assertSame('Adaeze Okafor', $row2['who']['name']);
        $this->assertSame('Administrator', $row2['who']['role']);
        $this->assertSame('Exported members list', $row2['action_label']);
        $this->assertSame('Members', $row2['record']);
        $this->assertSame('CSV, 1,248 rows', $row2['change']);
        $this->assertSame('access', $row2['type']);
        $this->assertSame('Access', $row2['type_label']);

        // Verify pagination and meta counts
        $response->assertJsonStructure([
            'success',
            'message',
            'data',
            'errors',
            'meta' => [
                'current_page',
                'per_page',
                'last_page',
                'total',
                'counts' => [
                    'all',
                    'financial',
                    'members',
                    'access',
                    'roles',
                ],
            ],
        ]);
        $this->assertSame(2, $response->json('meta.total'));
        $this->assertSame(2, $response->json('meta.counts.all'));
        $this->assertSame(2, $response->json('meta.counts.access'));
    }

    public function test_alias_audit_route_works_identically(): void
    {
        $superAdmin = $this->superAdmin();

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($superAdmin))
            ->getJson('/api/v1/admin/audit')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_filtering_by_type_tabs(): void
    {
        $superAdmin = $this->superAdmin();

        // 1 Access
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'member.viewed',
            'payload' => ['record' => 'IWH-001'],
        ]);

        // 1 Financial
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'savings.contribution.confirmed',
            'payload' => ['reference' => 'SAV-12345'],
        ]);

        // 1 Members
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'member.approved',
            'payload' => ['member_id' => 'IWH-002'],
        ]);

        // 1 Roles
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'staff.role-assigned',
            'payload' => ['role' => 'admin', 'previous_roles' => ['support']],
        ]);

        $headers = ['Authorization' => 'Bearer ' . $this->tokenFor($superAdmin)];

        // All tab
        $resAll = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?type=all')->assertOk();
        $this->assertSame(4, $resAll->json('meta.total'));
        $this->assertSame(4, $resAll->json('meta.counts.all'));
        $this->assertSame(1, $resAll->json('meta.counts.financial'));
        $this->assertSame(1, $resAll->json('meta.counts.members'));
        $this->assertSame(1, $resAll->json('meta.counts.access'));
        $this->assertSame(1, $resAll->json('meta.counts.roles'));

        // Financial tab
        $resFin = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?type=financial')->assertOk();
        $this->assertCount(1, $resFin->json('data'));
        $this->assertSame('financial', $resFin->json('data.0.type'));

        // Members tab
        $resMem = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?type=members')->assertOk();
        $this->assertCount(1, $resMem->json('data'));
        $this->assertSame('members', $resMem->json('data.0.type'));

        // Access tab
        $resAcc = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?type=access')->assertOk();
        $this->assertCount(1, $resAcc->json('data'));
        $this->assertSame('access', $resAcc->json('data.0.type'));

        // Roles tab
        $resRol = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?type=roles')->assertOk();
        $this->assertCount(1, $resRol->json('data'));
        $this->assertSame('roles', $resRol->json('data.0.type'));
    }

    public function test_filtering_by_date_presets(): void
    {
        $superAdmin = $this->superAdmin();

        // Created today
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'member.viewed',
            'created_at' => Carbon::now(),
        ]);

        // Created 5 days ago (within 7 days)
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'member.viewed',
            'created_at' => Carbon::now()->subDays(5),
        ]);

        // Created 20 days ago (within 30 days)
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'member.viewed',
            'created_at' => Carbon::now()->subDays(20),
        ]);

        // Created 45 days ago (older than 30 days)
        AuditLog::query()->create([
            'actor_id' => $superAdmin->id,
            'action' => 'member.viewed',
            'created_at' => Carbon::now()->subDays(45),
        ]);

        $headers = ['Authorization' => 'Bearer ' . $this->tokenFor($superAdmin)];

        // Today
        $resToday = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?date=today')->assertOk();
        $this->assertSame(1, $resToday->json('meta.total'));

        // Last 7 days
        $res7 = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?date=last_7_days')->assertOk();
        $this->assertSame(2, $res7->json('meta.total'));

        // Last 30 days
        $res30 = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?date=last_30_days')->assertOk();
        $this->assertSame(3, $res30->json('meta.total'));
    }

    public function test_search_by_actor_action_and_record(): void
    {
        $superAdmin = $this->superAdmin();

        $john = User::factory()->staff()->create([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
        ]);
        $john->syncRoles([Roles::ADMIN]);

        $jane = User::factory()->staff()->create([
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane.smith@example.com',
        ]);
        $jane->syncRoles([Roles::FINANCE]);

        AuditLog::query()->create([
            'actor_id' => $john->id,
            'action' => 'member.viewed',
            'payload' => ['record' => 'IWH-00412'],
        ]);

        AuditLog::query()->create([
            'actor_id' => $jane->id,
            'action' => 'members.exported',
            'payload' => ['record' => 'Members-Export-2026'],
        ]);

        $headers = ['Authorization' => 'Bearer ' . $this->tokenFor($superAdmin)];

        // Search actor name "John"
        $resJohn = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?search=John')->assertOk();
        $this->assertSame(1, $resJohn->json('meta.total'));
        $this->assertSame('John Doe', $resJohn->json('data.0.who.name'));

        // Search action "exported"
        $resAction = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?search=exported')->assertOk();
        $this->assertSame(1, $resAction->json('meta.total'));
        $this->assertSame('Exported members list', $resAction->json('data.0.action_label'));

        // Search record "IWH-00412"
        $resRecord = $this->withHeaders($headers)->getJson('/api/v1/admin/audit-logs?search=IWH-00412')->assertOk();
        $this->assertSame(1, $resRecord->json('meta.total'));
        $this->assertSame('IWH-00412', $resRecord->json('data.0.record'));
    }

    public function test_pagination_per_page(): void
    {
        $superAdmin = $this->superAdmin();

        for ($i = 1; $i <= 25; $i++) {
            AuditLog::query()->create([
                'actor_id' => $superAdmin->id,
                'action' => 'member.viewed',
                'payload' => ['record' => 'REC-' . $i],
            ]);
        }

        $res = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($superAdmin))
            ->getJson('/api/v1/admin/audit-logs?per_page=10&page=2')
            ->assertOk();

        $this->assertSame(2, $res->json('meta.current_page'));
        $this->assertSame(10, $res->json('meta.per_page'));
        $this->assertSame(3, $res->json('meta.last_page'));
        $this->assertSame(25, $res->json('meta.total'));
        $this->assertCount(10, $res->json('data'));
    }

    public function test_system_actor_when_actor_is_null(): void
    {
        $superAdmin = $this->superAdmin();

        AuditLog::query()->create([
            'actor_id' => null,
            'action' => 'savings.month.auto-closed',
            'payload' => ['month' => '2026-10'],
        ]);

        $res = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($superAdmin))
            ->getJson('/api/v1/admin/audit-logs')
            ->assertOk();

        $this->assertSame('System', $res->json('data.0.who.name'));
        $this->assertSame('System', $res->json('data.0.who.role'));
        $this->assertNull($res->json('data.0.who.id'));
    }

    public function test_viewing_member_record_automatically_creates_audit_log(): void
    {
        $superAdmin = $this->superAdmin();

        $admin = User::factory()->staff()->create([
            'first_name' => 'Adaeze',
            'last_name' => 'Okafor',
            'email' => 'adaeze.admin@example.com',
        ]);
        $admin->syncRoles([Roles::ADMIN]);

        $member = User::factory()->member()->create([
            'member_id' => 'IWH-00412',
            'first_name' => 'Ngozi',
            'last_name' => 'Eze',
        ]);

        // Admin views the member record
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->getJson("/api/v1/admin/members/{$member->id}")
            ->assertOk();

        \Illuminate\Support\Facades\Auth::forgetGuards();

        // Super-admin inspects the audit log
        $res = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($superAdmin))
            ->getJson('/api/v1/admin/audit-logs')
            ->assertOk();

        $this->assertSame(1, $res->json('meta.total'));
        $log = $res->json('data.0');

        $this->assertSame('Adaeze Okafor', $log['who']['name']);
        $this->assertSame('Administrator', $log['who']['role']);
        $this->assertSame('Viewed member record', $log['action_label']);
        $this->assertSame('IWH-00412', $log['record']);
        $this->assertSame('—', $log['change']);
        $this->assertSame('access', $log['type']);
        $this->assertSame('Access', $log['type_label']);
        $this->assertSame('Adaeze Okafor (Administrator) - Viewed member record', $log['summary']);
    }
}

