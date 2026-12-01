<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\PayoutAccountChangeStatus;
use App\Mail\SystemNotificationMail;
use App\Models\AuditLog;
use App\Models\PayoutBankAccount;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class UpdateMemberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Carbon::setTestNow('2026-01-15 10:00:00');
        Mail::fake();
        Http::preventStrayRequests();
        config(['services.paystack.verify_accounts' => false]);
        Http::fake([
            'api.paystack.co/bank*' => Http::response([
                'status' => true,
                'data' => [
                    ['name' => 'GTBank', 'code' => '058'],
                    ['name' => 'Access Bank', 'code' => '044'],
                ],
            ]),
        ]);
    }

    private function actingAsRole(string $role): static
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles([$role]);

        return $this->withHeader('Authorization', 'Bearer '.$staff->createToken('test', ['*'])->plainTextToken);
    }

    private function member(): User
    {
        $cycle = SavingsCycle::query()->create([
            'year' => 2026,
            'minimum_per_payment' => '10000.00',
            'platform_charge_per_payment' => '100.00',
            'mid_year_cutoff_month' => 'September',
            'payout_date' => '2026-12-14',
        ]);

        return User::factory()->member()->create([
            'email' => 'old@example.com',
            'savings_cycle_id' => $cycle->id,
        ]);
    }

    private function url(User $member): string
    {
        return "/api/v1/admin/members/{$member->id}";
    }

    public function test_admin_edits_details_and_the_change_is_logged_with_the_reason(): void
    {
        $member = $this->member();
        PayoutBankAccount::factory()->create(['user_id' => $member->id, 'account_number' => '1111111111']);
        $pending = PayoutBankAccountChangeRequest::factory()->create([
            'user_id' => $member->id,
            'status' => PayoutAccountChangeStatus::PENDING,
        ]);
        $oldPhone = $member->phone;

        // Bank details are included, so this needs a super administrator
        $this->actingAsRole(Roles::SUPER_ADMIN)
            ->patchJson($this->url($member), [
                'reason' => 'Member called support',
                'dob' => '1988-04-14',
                'phone' => '0803 555 4412',
                'email' => 'New@Example.com',
                'state_of_residence' => 'Lagos',
                'residential_address' => '14 Adeola Odeku St, Victoria Island',
                'next_of_kin_name' => 'Tunde Adebayo',
                'next_of_kin_phone' => '0803 555 0198',
                'bank_code' => '058',
                'account_number' => '0123456789',
                'monthly_target' => 25000,
            ])
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.phone', '+2348035554412')
            ->assertJsonPath('data.next_of_kin.name', 'Tunde Adebayo')
            ->assertJsonPath('data.payout_account.bank_name', 'GTBank')
            ->assertJsonPath('data.payout_account.account_number_last_four', '6789');

        $this->assertSame('0123456789', $member->payoutBankAccount()->value('account_number'));
        $this->assertNotNull($member->payoutBankAccount()->value('set_by_id'));
        $this->assertNotNull($member->fresh()->securityHoldEndsAt());
        $this->assertSame('25000.00', $member->savingsMonths()->firstOrFail()->target_amount);
        $this->assertSame(PayoutAccountChangeStatus::REJECTED, $pending->fresh()->status);

        $log = AuditLog::query()->where('action', 'member.updated')->sole();
        $this->assertTrue(Str::isUuid($log->id));
        $this->assertSame('Member called support', $log->payload['reason']);
        $this->assertSame($oldPhone, $log->payload['changes']['phone']['from']);
        $this->assertSame('old@example.com', $log->payload['changes']['email']['from']);
        $this->assertStringContainsString('Reason: Member called support', $log->resolveChange());
        $this->assertStringNotContainsString('0123456789', json_encode($log->payload));

        Mail::assertSent(SystemNotificationMail::class, fn ($mail): bool => $mail->hasTo('old@example.com'));
        Mail::assertSent(SystemNotificationMail::class, fn ($mail): bool => $mail->hasTo('new@example.com'));
    }

    public function test_only_fields_that_differ_are_recorded(): void
    {
        $member = $this->member();

        $this->actingAsRole(Roles::ADMIN)
            ->patchJson($this->url($member), [
                'reason' => 'Address correction',
                'email' => 'old@example.com',
                'residential_address' => '1 New Street',
            ])
            ->assertOk();

        $log = AuditLog::query()->where('action', 'member.updated')->sole();
        $this->assertSame(['residential_address'], $log->payload['changed_fields']);

        $this->patchJson($this->url($member), ['reason' => 'Again', 'residential_address' => '1 New Street'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'no_member_changes');
    }

    public function test_invalid_edits_change_nothing(): void
    {
        $member = $this->member();
        $other = User::factory()->member()->create(['email' => 'taken@example.com']);

        $this->actingAsRole(Roles::SUPER_ADMIN)
            ->patchJson($this->url($member), ['residential_address' => '1 New Street'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->patchJson($this->url($member), ['reason' => 'Fix', 'email' => $other->email, 'first_name' => 'X'])
            ->assertJsonValidationErrors(['email', 'first_name']);

        // A target below the minimum rolls back the other changes too
        $this->patchJson($this->url($member), ['reason' => 'Fix', 'residential_address' => '1 New Street', 'monthly_target' => 500])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_savings_target');

        $this->assertNotSame('1 New Street', $member->fresh()->residential_address);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'member.updated']);
    }

    public function test_guests_and_view_only_staff_cannot_edit(): void
    {
        $member = $this->member();

        $this->patchJson($this->url($member), ['reason' => 'Fix'])->assertUnauthorized();

        foreach ([Roles::FINANCE, Roles::SUPPORT] as $role) {
            $this->actingAsRole($role)->patchJson($this->url($member), ['reason' => 'Fix'])->assertForbidden();
            $this->getJson('/api/v1/admin/banks')->assertForbidden();
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_an_admin_cannot_change_how_a_member_signs_in(): void
    {
        $member = $this->member();
        $phone = $member->phone;

        $this->actingAsRole(Roles::ADMIN)
            ->patchJson($this->url($member), ['reason' => 'Fix', 'email' => 'attacker@example.com'])
            ->assertForbidden();
        $this->patchJson($this->url($member), ['reason' => 'Fix', 'phone' => '0803 555 4412'])
            ->assertForbidden();

        $this->assertSame('old@example.com', $member->fresh()->email);
        $this->assertSame($phone, $member->fresh()->phone);

        // Sending the current values back with another change is fine
        $this->patchJson($this->url($member), [
            'reason' => 'Address correction',
            'email' => 'OLD@example.com',
            'phone' => $phone,
            'residential_address' => '1 New Street',
        ])->assertOk();
    }

    public function test_an_admin_cannot_change_where_a_member_is_paid(): void
    {
        $member = $this->member();
        PayoutBankAccount::factory()->create(['user_id' => $member->id, 'account_number' => '1111111111']);

        $this->actingAsRole(Roles::ADMIN)
            ->patchJson($this->url($member), ['reason' => 'Fix', 'account_number' => '2222222222'])
            ->assertForbidden();
        $this->patchJson($this->url($member), ['reason' => 'Fix', 'bank_code' => '044'])
            ->assertForbidden();

        $this->assertSame('1111111111', $member->payoutBankAccount()->value('account_number'));
    }

    public function test_an_admin_cannot_change_the_role_of_a_super_administrator(): void
    {
        $superAdmin = User::factory()->staff()->create();
        $superAdmin->assignRole(Roles::SUPER_ADMIN);

        $this->actingAsRole(Roles::ADMIN)
            ->patchJson("/api/v1/admin/staff/{$superAdmin->id}/role", ['role' => Roles::SUPPORT])
            ->assertForbidden();

        $this->assertTrue($superAdmin->fresh()->hasRole(Roles::SUPER_ADMIN));
    }

    public function test_admin_can_search_the_bank_list(): void
    {
        $this->actingAsRole(Roles::ADMIN)
            ->getJson('/api/v1/admin/banks?search=gt&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.code', '058')
            ->assertJsonPath('meta.total', 1);
    }
}
