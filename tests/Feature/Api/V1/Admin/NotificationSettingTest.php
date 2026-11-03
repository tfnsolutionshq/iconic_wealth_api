<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\NotificationEvent;
use App\Models\AuditLog;
use App\Models\NotificationSetting;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function adminWithPermissions(array $permissions = []): User
    {
        $admin = User::factory()->staff()->create([
            'first_name' => 'Chioma',
            'last_name'  => 'Okoro',
            'email'      => 'chioma.admin@example.com',
        ]);
        $admin->syncRoles([Roles::ADMIN]);

        if (! empty($permissions)) {
            $admin->givePermissionTo($permissions);
        }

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

    public function test_unauthenticated_request_to_list_settings_returns_401(): void
    {
        $this->getJson('/api/v1/admin/notification-settings')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_member_cannot_access_notification_settings(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($member))
            ->getJson('/api/v1/admin/notification-settings')
            ->assertForbidden();
    }

    public function test_staff_without_view_permission_cannot_access_notification_settings(): void
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles([]); // No roles or permissions

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($staff))
            ->getJson('/api/v1/admin/notification-settings')
            ->assertForbidden();
    }

    public function test_admin_can_retrieve_notification_settings_with_all_six_events(): void
    {
        $admin = $this->adminWithPermissions([Permissions::NOTIFICATION_SETTINGS_VIEW]);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->getJson('/api/v1/admin/notification-settings')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Notification settings retrieved successfully.');

        $data = $response->json('data');

        // Top-level reminder_days is global, not per-event
        $this->assertSame([1, 3, 5], $data['reminder_days']);
        $this->assertSame([1, 3, 5], $data['available_reminder_days']);

        $settings = $data['settings'];
        $this->assertCount(6, $settings);

        $expectedEvents = [
            'payment_due_reminder'   => 'Payment due reminder',
            'payment_received'       => 'Payment received',
            'payment_failed'         => 'Payment failed',
            'payout_ready'           => 'Payout ready',
            'new_registration'       => 'New registration',
            'year_end_announcement'  => 'Year-end announcement',
        ];

        foreach ($settings as $item) {
            $this->assertTrue(Str::isUuid($item['id']));
            $this->assertArrayHasKey($item['event'], $expectedEvents);
            $this->assertSame($expectedEvents[$item['event']], $item['event_label']);

            // Verify all 4 channels are present as booleans
            $this->assertIsBool($item['in_app']);
            $this->assertIsBool($item['email']);
            $this->assertIsBool($item['sms']);
            $this->assertIsBool($item['whatsapp']);

            // Verify channels map structure
            $this->assertSame($item['in_app'], $item['channels']['in_app']);
            $this->assertSame($item['email'], $item['channels']['email']);
            $this->assertSame($item['sms'], $item['channels']['sms']);
            $this->assertSame($item['whatsapp'], $item['channels']['whatsapp']);

            // No per-event reminder_days any more
            $this->assertArrayNotHasKey('reminder_days', $item);
            $this->assertArrayNotHasKey('available_reminder_days', $item);
        }
    }

    public function test_admin_can_batch_update_notification_channels(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_VIEW,
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        $payload = [
            'settings' => [
                [
                    'event'    => NotificationEvent::PAYMENT_DUE_REMINDER->value,
                    'in_app'   => true,
                    'email'    => true,
                    'sms'      => true,
                    'whatsapp' => true,
                ],
                [
                    'event'    => NotificationEvent::PAYMENT_RECEIVED->value,
                    'in_app'   => true,
                    'email'    => false,
                    'sms'      => true,
                    'whatsapp' => false,
                ],
            ],
        ];

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->putJson('/api/v1/admin/notification-settings', $payload)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Notification settings updated successfully.');

        // Verify in DB
        $dueReminder = NotificationSetting::where('event', NotificationEvent::PAYMENT_DUE_REMINDER->value)->first();
        $this->assertNotNull($dueReminder);
        $this->assertTrue($dueReminder->sms);
        $this->assertTrue($dueReminder->whatsapp);
        $this->assertSame($admin->id, $dueReminder->updated_by_id);

        $paymentReceived = NotificationSetting::where('event', NotificationEvent::PAYMENT_RECEIVED->value)->first();
        $this->assertNotNull($paymentReceived);
        $this->assertFalse($paymentReceived->email);
        $this->assertTrue($paymentReceived->sms);
        $this->assertFalse($paymentReceived->whatsapp);

        // Verify audit log entry was created
        $audit = AuditLog::where('action', 'notification_settings.updated')->latest()->first();
        $this->assertNotNull($audit);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('Notification settings', $audit->resolveRecord());
        $this->assertSame('Updated notification settings', $audit->resolveActionLabel());
    }

    public function test_admin_can_update_single_event_settings_via_put(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_VIEW,
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        $payload = [
            'event'    => NotificationEvent::PAYOUT_READY->value,
            'in_app'   => true,
            'email'    => true,
            'sms'      => true,
            'whatsapp' => true,
        ];

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->putJson('/api/v1/admin/notification-settings', $payload)
            ->assertOk()
            ->assertJsonPath('success', true);

        $setting = NotificationSetting::where('event', NotificationEvent::PAYOUT_READY->value)->first();
        $this->assertTrue($setting->sms);
        $this->assertTrue($setting->whatsapp);
    }

    public function test_admin_can_patch_specific_event_channels(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_VIEW,
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->patchJson('/api/v1/admin/notification-settings/' . NotificationEvent::NEW_REGISTRATION->value, [
                'whatsapp' => true,
                'sms'      => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $setting = NotificationSetting::where('event', NotificationEvent::NEW_REGISTRATION->value)->first();
        $this->assertTrue($setting->whatsapp);
        $this->assertTrue($setting->sms);
        $this->assertTrue($setting->in_app);  // Preserved
        $this->assertTrue($setting->email);   // Preserved
    }

    public function test_patching_invalid_event_returns_404(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->patchJson('/api/v1/admin/notification-settings/invalid_event_name', [
                'whatsapp' => true,
            ])
            ->assertNotFound();
    }

    public function test_update_validates_inputs_strictly(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        // Invalid event name
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->putJson('/api/v1/admin/notification-settings', [
                'event' => 'fake_event_name',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event']);

        // Non-boolean channel toggle
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->putJson('/api/v1/admin/notification-settings', [
                'event'  => NotificationEvent::PAYMENT_FAILED->value,
                'in_app' => 'not-a-bool',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['in_app']);
    }

    public function test_admin_can_update_global_reminder_days(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_VIEW,
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        // Update to only [1, 3]
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->patchJson('/api/v1/admin/notification-settings/reminder-days', [
                'reminder_days' => [1, 3],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.reminder_days', [1, 3])
            ->assertJsonPath('data.available_reminder_days', [1, 3, 5]);

        // Confirm persisted in platform_settings
        $this->assertSame([1, 3], PlatformSetting::getReminder());

        // Audit log entry written
        $audit = AuditLog::where('action', 'notification_settings.updated')->latest()->first();
        $this->assertNotNull($audit);
        $this->assertSame($admin->id, $audit->actor_id);
    }

    public function test_reminder_days_validation_rejects_invalid_values(): void
    {
        $admin = $this->adminWithPermissions([
            Permissions::NOTIFICATION_SETTINGS_UPDATE,
        ]);

        // Day 7 is not in [1, 3, 5]
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->patchJson('/api/v1/admin/notification-settings/reminder-days', [
                'reminder_days' => [7],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reminder_days.0']);

        // Empty array not allowed
        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->patchJson('/api/v1/admin/notification-settings/reminder-days', [
                'reminder_days' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reminder_days']);
    }

    public function test_reminder_days_endpoint_requires_update_permission(): void
    {
        // Use a staff user with no roles/permissions at all
        $staff = User::factory()->staff()->create();
        $staff->syncRoles([]);

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($staff))
            ->patchJson('/api/v1/admin/notification-settings/reminder-days', [
                'reminder_days' => [1, 3, 5],
            ])
            ->assertForbidden();
    }

    public function test_get_response_includes_global_reminder_days_from_platform_settings(): void
    {
        $admin = $this->adminWithPermissions([Permissions::NOTIFICATION_SETTINGS_VIEW]);

        // Manually set a non-default value in platform_settings
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'notification_reminder_days'],
            ['value' => [3, 5]]
        );

        $this->withHeader('Authorization', 'Bearer ' . $this->tokenFor($admin))
            ->getJson('/api/v1/admin/notification-settings')
            ->assertOk()
            ->assertJsonPath('data.reminder_days', [3, 5]);
    }
}
