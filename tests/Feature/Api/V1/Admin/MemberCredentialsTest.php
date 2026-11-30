<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Admin;

use App\Mail\MemberCredentialsMail;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MemberCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function actingAsRole(string $role): static
    {
        $staff = User::factory()->staff()->create();
        $staff->syncRoles([$role]);

        return $this->withHeader('Authorization', 'Bearer '.$staff->createToken('test', ['*'])->plainTextToken);
    }

    private function url(User $member): string
    {
        return "/api/v1/admin/members/{$member->id}/credentials";
    }

    public function test_password_reset_kills_the_old_password_and_the_link_sets_a_new_one(): void
    {
        Mail::fake();
        $member = User::factory()->member()->create(['last_login_at' => now()]);
        $member->createToken('phone');

        $this->actingAsRole(Roles::ADMIN)
            ->postJson($this->url($member), ['action' => 'reset_password', 'channel' => 'email'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse(Hash::check('Password123', $member->fresh()->password));
        $this->assertSame(0, $member->tokens()->count());

        $log = AuditLog::query()->where('action', 'member.password_reset_sent')->sole();
        $this->assertTrue(Str::isUuid($log->id));

        $token = '';
        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) use ($member, &$token): bool {
            parse_str((string) parse_url($mail->url, PHP_URL_QUERY), $query);
            $token = $query['token'];

            return $mail->hasTo($member->email) && ! $mail->isInvite;
        });
        $this->assertStringNotContainsString($token, json_encode($log->payload));

        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $member->email,
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPassword123', $member->fresh()->password));
    }

    public function test_invite_is_only_for_members_who_never_signed_in(): void
    {
        Mail::fake();
        $new = User::factory()->member()->create();
        $returning = User::factory()->member()->create(['last_login_at' => now()]);
        $payload = ['action' => 'resend_invite', 'channel' => 'email'];

        $this->actingAsRole(Roles::ADMIN)->postJson($this->url($new), $payload)->assertOk();

        // An invite leaves the current password alone
        $this->assertTrue(Hash::check('Password123', $new->fresh()->password));
        Mail::assertSent(MemberCredentialsMail::class, fn (MemberCredentialsMail $mail): bool => $mail->isInvite);
        $this->assertStringContainsString(
            'Set your password',
            (new MemberCredentialsMail('Funmi', 'https://example.com', 60, true))->render()
        );

        $this->postJson($this->url($returning), $payload)
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'member_already_activated');
    }

    public function test_unavailable_sms_and_inactive_members_are_refused_without_changes(): void
    {
        Mail::fake();
        $member = User::factory()->member()->create();
        $pending = User::factory()->member()->pendingApproval()->create();
        $this->actingAsRole(Roles::ADMIN);

        foreach (['sms', 'email_and_sms'] as $channel) {
            $this->postJson($this->url($member), ['action' => 'reset_password', 'channel' => $channel])
                ->assertStatus(422)
                ->assertJsonPath('errors.code.0', 'sms_not_configured');
        }

        $this->postJson($this->url($pending), ['action' => 'reset_password', 'channel' => 'email'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'member_not_active');

        $this->assertTrue(Hash::check('Password123', $member->fresh()->password));
        Mail::assertNothingSent();
    }

    public function test_failed_delivery_leaves_the_password_working(): void
    {
        $member = User::factory()->member()->create();
        $member->createToken('phone');
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

        $this->actingAsRole(Roles::ADMIN)
            ->postJson($this->url($member), ['action' => 'reset_password', 'channel' => 'email'])
            ->assertStatus(502)
            ->assertJsonPath('errors.code.0', 'credentials_delivery_failed');

        $this->assertTrue(Hash::check('Password123', $member->fresh()->password));
        $this->assertSame(1, $member->tokens()->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'member.password_reset_sent']);
    }

    private function enableTermii(): void
    {
        config([
            'services.sms.driver' => 'termii',
            'services.termii.api_key' => 'test-key',
            'services.termii.base_url' => 'https://v3.api.termii.com',
            'services.termii.channel' => 'dnd',
            'services.termii.fallback_channel' => 'generic',
        ]);
        Http::preventStrayRequests();
    }

    public function test_sms_sends_the_link_through_termii(): void
    {
        $this->enableTermii();
        Mail::fake();
        Http::fake(['v3.api.termii.com/*' => Http::response(['code' => 'ok', 'message_id' => '1'])]);
        $member = User::factory()->member()->create(['phone' => '+2348035554412']);

        $this->actingAsRole(Roles::ADMIN)
            ->postJson($this->url($member), ['action' => 'reset_password', 'channel' => 'sms'])
            ->assertOk()
            ->assertJsonPath('data.sent', ['sms']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['to'] === '2348035554412'
            && $request['channel'] === 'dnd'
            && str_contains($request['sms'], 'token='));
        Mail::assertNothingSent();
        $this->assertFalse(Hash::check('Password123', $member->fresh()->password));
    }

    public function test_sms_retries_on_the_fallback_route_and_a_partial_failure_is_reported(): void
    {
        $this->enableTermii();
        Mail::fake();
        Http::fake(['v3.api.termii.com/*' => Http::response(['message' => 'Insufficient balance'], 400)]);
        $member = User::factory()->member()->create();

        $this->actingAsRole(Roles::ADMIN)
            ->postJson($this->url($member), ['action' => 'reset_password', 'channel' => 'email_and_sms'])
            ->assertOk()
            ->assertJsonPath('data.sent', ['email'])
            ->assertJsonPath('data.failed', ['sms']);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['channel'] === 'generic');
    }

    public function test_failed_sms_only_delivery_changes_nothing(): void
    {
        $this->enableTermii();
        Http::fake(['v3.api.termii.com/*' => Http::response([], 500)]);
        $member = User::factory()->member()->create();

        $this->actingAsRole(Roles::ADMIN)
            ->postJson($this->url($member), ['action' => 'reset_password', 'channel' => 'sms'])
            ->assertStatus(502);

        $this->assertTrue(Hash::check('Password123', $member->fresh()->password));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'member.password_reset_sent']);

        $member->forceFill(['phone' => null])->save();

        $this->postJson($this->url($member), ['action' => 'reset_password', 'channel' => 'sms'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'member_has_no_phone');
    }

    public function test_guests_and_view_only_staff_are_rejected(): void
    {
        $member = User::factory()->member()->create();
        $payload = ['action' => 'reset_password', 'channel' => 'email'];

        $this->postJson($this->url($member), $payload)->assertUnauthorized();
        $this->actingAsRole(Roles::SUPPORT)->postJson($this->url($member), $payload)->assertForbidden();
    }
}
