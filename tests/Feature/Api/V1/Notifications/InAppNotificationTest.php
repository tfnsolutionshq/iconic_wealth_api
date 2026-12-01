<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Notifications;

use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Enums\NotificationEvent;
use App\Enums\SavingsMonthStatus;
use App\Models\InAppNotification;
use App\Models\NotificationSetting;
use App\Models\PayoutBankAccount;
use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\NotificationSettingSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SavingsSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class InAppNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const NOTIFICATIONS_URL = '/api/v1/notifications';
    private const ANNOUNCEMENTS_URL = '/api/v1/admin/announcements';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SavingsSettingSeeder::class);
        $this->seed(NotificationSettingSeeder::class);

        SavingsCycle::query()->firstOrCreate(
            ['year' => 2026],
            [
                'minimum_per_payment'         => '10000.00',
                'platform_charge_per_payment' => '100.00',
                'mid_year_cutoff_month'       => 'September',
                'payout_date'                 => '2026-12-14',
            ]
        );

        Http::preventStrayRequests();
        Http::fake([
            'api.paystack.co/transaction/initialize' => fn ($request) => Http::response([
                'status' => true,
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/test',
                    'access_code' => 'ac_test',
                    'reference' => $request->data()['reference'] ?? 'ref',
                ],
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function member(string $approvedAt = '2026-01-05 09:00:00'): User
    {
        $cycle = SavingsCycle::forYear(2026);

        $member = User::factory()->member()->create([
            'approved_at'      => $approvedAt,
            'savings_cycle_id' => $cycle?->id,
        ]);
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function admin(): User
    {
        $admin = User::factory()->staff()->create();
        $admin->assignRole(Roles::ADMIN);

        return $admin;
    }

    public function test_notifications_endpoints_require_authentication(): void
    {
        $this->getJson(self::NOTIFICATIONS_URL)->assertStatus(401);
        $this->postJson(self::NOTIFICATIONS_URL.'/read-all')->assertStatus(401);
        $this->getJson(self::ANNOUNCEMENTS_URL)->assertStatus(401);
        $this->postJson(self::ANNOUNCEMENTS_URL, ['message' => 'Test announcement'])->assertStatus(401);
        $this->deleteJson(self::ANNOUNCEMENTS_URL.'/'.Str::uuid())->assertStatus(401);
    }

    public function test_endpoints_enforce_permissions(): void
    {
        $unassignedUser = User::factory()->member()->create();
        $member = $this->member();

        $this->actingAs($unassignedUser)
            ->getJson(self::NOTIFICATIONS_URL)
            ->assertStatus(403);

        $this->actingAs($member)
            ->getJson(self::ANNOUNCEMENTS_URL)
            ->assertStatus(403);

        $this->actingAs($member)
            ->postJson(self::ANNOUNCEMENTS_URL, ['message' => 'Test announcement'])
            ->assertStatus(403);

        $admin = $this->admin();
        $announcement = \App\Models\Announcement::query()->create([
            'created_by_id' => $admin->id,
            'type' => 'community_announcement',
            'title' => 'Notice',
            'message' => 'Scheduled maintenance notice.',
            'recipients_count' => 0,
        ]);

        $this->actingAs($member)
            ->deleteJson(self::ANNOUNCEMENTS_URL.'/'.$announcement->id)
            ->assertStatus(403);

        $staffWithoutPerm = User::factory()->staff()->create();
        $staffWithoutPerm->assignRole(Roles::SUPPORT);

        $this->actingAs($staffWithoutPerm)
            ->deleteJson(self::ANNOUNCEMENTS_URL.'/'.$announcement->id)
            ->assertStatus(403);
    }

    public function test_contribution_recorded_dispatches_in_app_notification_with_exact_format(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-15 10:00:00'));

        $member = $this->member('2026-01-05 09:00:00');
        $august = $member->savingsMonths()->create([
            'year' => 2026,
            'month' => 8,
            'period' => '2026-08',
            'target_amount' => '25000.00',
            'status' => SavingsMonthStatus::OPEN,
        ]);

        // Money already reached August, so the member is in sync
        SavingsContribution::query()->create([
            'member_id' => $member->id,
            'savings_month_id' => $august->id,
            'reference' => 'IWH-SAV-SYNCED',
            'amount' => '1000.00',
            'platform_charge' => '0.00',
            'net_amount' => '1000.00',
            'channel' => 'paystack',
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        // Pay 20,000 -> 20,000 credited to August, 20,100 charged
        $resp = $this->actingAs($member)
            ->postJson('/api/v1/savings/contributions', ['amount' => 20000])
            ->assertStatus(201);

        $contribution = SavingsContribution::where('reference', $resp->json('data.contribution.reference'))->firstOrFail();
        app(ConfirmSavingsContributionAction::class)->confirm($contribution, 'ps-ref');

        $inbox = $this->actingAs($member)
            ->getJson(self::NOTIFICATIONS_URL)
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.event', NotificationEvent::PAYMENT_RECEIVED->value)
            ->assertJsonPath('data.0.title', 'Contribution recorded')
            ->assertJsonPath('data.0.message', '₦20,000 added to August savings.')
            ->assertJsonPath('data.0.is_read', false);

        $this->assertTrue(Str::isUuid($inbox->json('data.0.id')));
    }

    public function test_payment_due_reminder_command_sends_formatted_reminder_and_deduplicates(): void
    {
        // September closes Mon 5 Oct 2026. 5 days before is 30 Sep 2026.
        Carbon::setTestNow(Carbon::parse('2026-09-30 08:00:00'));

        $member = $this->member('2026-01-05 09:00:00');
        $september = $member->savingsMonths()->create([
            'year' => 2026,
            'month' => 9,
            'period' => '2026-09',
            'target_amount' => '25000.00',
            'status' => SavingsMonthStatus::OPEN,
        ]);

        SavingsContribution::create([
            'member_id' => $member->id,
            'savings_month_id' => $september->id,
            'reference' => 'IWH-SAV-SEP-1',
            'amount' => '15100.00',
            'platform_charge' => '100.00',
            'net_amount' => '15000.00',
            'channel' => 'paystack',
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        // Run reminder command twice to verify deduplication
        $this->artisan('savings:send-payment-reminders')->assertSuccessful();
        $this->artisan('savings:send-payment-reminders')->assertSuccessful();

        $this->actingAs($member)
            ->getJson(self::NOTIFICATIONS_URL)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event', NotificationEvent::PAYMENT_DUE_REMINDER->value)
            ->assertJsonPath('data.0.title', '₦10,000 to go to your September target')
            ->assertJsonPath('data.0.message', 'September closes Mon 5 Oct. You’ve saved ₦15,000 of ₦25,000.');
    }

    public function test_admin_can_broadcast_community_announcement_to_active_members(): void
    {
        $admin = $this->admin();
        $member1 = $this->member();
        $member2 = $this->member();
        $pendingMember = User::factory()->member()->pendingApproval()->create();

        $this->actingAs($admin)
            ->postJson(self::ANNOUNCEMENTS_URL, [
                'title' => 'Community announcement',
                'message' => 'The annual general meeting holds on 14 Nov. Details to follow.',
                'type' => 'community_announcement',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.recipients_count', 2);

        $this->actingAs($member1)
            ->getJson(self::NOTIFICATIONS_URL)
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Community announcement')
            ->assertJsonPath('data.0.message', 'The annual general meeting holds on 14 Nov. Details to follow.')
            ->assertJsonPath('data.0.category', 'announcement');

        $this->assertDatabaseHas('in_app_notifications', ['user_id' => $member2->id]);
        $this->assertDatabaseMissing('in_app_notifications', ['user_id' => $pendingMember->id]);
    }

    public function test_admin_can_list_view_and_delete_announcements(): void
    {
        $admin = $this->admin();
        $member = $this->member();

        $first = $this->actingAs($admin)
            ->postJson(self::ANNOUNCEMENTS_URL, [
                'title' => 'Community announcement',
                'message' => 'The annual general meeting holds on 14 Nov.',
                'type' => 'community_announcement',
            ])
            ->assertStatus(201);

        $firstId = $first->json('data.id');
        $this->assertTrue(Str::isUuid($firstId));

        $this->actingAs($admin)
            ->postJson(self::ANNOUNCEMENTS_URL, [
                'title' => 'Year-end notice',
                'message' => 'Payouts start 14 Dec.',
                'type' => 'year_end_announcement',
            ])
            ->assertStatus(201);

        // List with pagination, filter, and search
        $this->actingAs($admin)
            ->getJson(self::ANNOUNCEMENTS_URL.'?per_page=1&type=community_announcement&search=annual')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('data.0.id', $firstId)
            ->assertJsonPath('data.0.recipients_count', 1);

        // Show single announcement
        $this->actingAs($admin)
            ->getJson(self::ANNOUNCEMENTS_URL."/{$firstId}")
            ->assertOk()
            ->assertJsonPath('data.title', 'Community announcement');

        // Delete announcement cascades to member notifications
        $this->assertDatabaseHas('in_app_notifications', [
            'user_id' => $member->id,
            'announcement_id' => $firstId,
        ]);

        $this->actingAs($admin)
            ->deleteJson(self::ANNOUNCEMENTS_URL."/{$firstId}")
            ->assertOk();

        $this->assertDatabaseMissing('announcements', ['id' => $firstId]);
        $this->assertDatabaseMissing('in_app_notifications', ['announcement_id' => $firstId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'announcement.deleted']);
    }

    public function test_other_member_activities_and_in_app_setting_toggle_and_read_actions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00'));

        $admin = $this->admin();
        $member = $this->member();
        $otherMember = $this->member();

        // Setting target triggers activity notification
        $this->actingAs($member)
            ->postJson('/api/v1/savings/target', ['target_amount' => 25000])
            ->assertOk();

        // Request withdrawal triggers wallet notification
        $member->wallet()->create(['balance' => '50000.00']);
        PayoutBankAccount::factory()->create(['user_id' => $member->id]);
        $this->actingAs($member)
            ->postJson('/api/v1/wallet/withdraw', ['amount' => 10000])
            ->assertStatus(201);

        $list = $this->actingAs($member)
            ->getJson(self::NOTIFICATIONS_URL.'?per_page=1&status=unread')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.unread_count', 2);

        $firstId = $list->json('data.0.id');

        // Another member cannot mark this notification as read
        $this->actingAs($otherMember)
            ->postJson(self::NOTIFICATIONS_URL."/{$firstId}/read")
            ->assertStatus(404);

        // Owner marks single notification as read
        $this->actingAs($member)
            ->postJson(self::NOTIFICATIONS_URL."/{$firstId}/read")
            ->assertOk()
            ->assertJsonPath('data.is_read', true);

        // Search works and unread_count decreased to 1
        $this->actingAs($member)
            ->getJson(self::NOTIFICATIONS_URL.'?search=withdrawal')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1);

        // Mark all as read
        $this->actingAs($member)
            ->postJson(self::NOTIFICATIONS_URL.'/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked_count', 1);

        // Disabling in_app toggle for PAYMENT_RECEIVED suppresses payment_received notifications
        NotificationSetting::where('event', NotificationEvent::PAYMENT_RECEIVED->value)
            ->update(['in_app' => false]);

        $month = $member->savingsMonths()->firstOrFail();
        $contribution = SavingsContribution::create([
            'member_id' => $member->id,
            'savings_month_id' => $month->id,
            'reference' => 'IWH-SAV-SUPPRESSED',
            'amount' => '10100.00',
            'platform_charge' => '100.00',
            'net_amount' => '10000.00',
            'channel' => 'paystack',
            'status' => 'pending',
        ]);

        app(ConfirmSavingsContributionAction::class)->confirm($contribution, 'ps-suppressed');

        $this->assertDatabaseMissing('in_app_notifications', [
            'user_id' => $member->id,
            'event' => NotificationEvent::PAYMENT_RECEIVED->value,
        ]);
    }
}
