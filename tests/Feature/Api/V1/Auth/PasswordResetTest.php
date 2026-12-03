<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Auth;

use App\Mail\PasswordResetLinkMail;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const FORGOT = '/api/v1/auth/forgot-password';

    private const RESET = '/api/v1/auth/reset-password';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function member(string $email = 'ada.obi@example.com'): User
    {
        return User::factory()->member()->create([
            'email' => $email,
            'password' => 'Password123',
        ]);
    }

    private function requestResetLink(string $email): void
    {
        $this->postJson(self::FORGOT, ['email' => $email])->assertOk();
    }

    private function tokenFromMail(): string
    {
        $token = null;

        Mail::assertSent(PasswordResetLinkMail::class, function (PasswordResetLinkMail $mail) use (&$token): bool {
            $query = (string) parse_url($mail->resetUrl, PHP_URL_QUERY);
            parse_str($query, $params);
            $token = $params['token'] ?? null;

            return true;
        });

        return (string) $token;
    }

    /**
     * @return array<string, string>
     */
    private function resetPayload(string $email, string $token, array $overrides = []): array
    {
        return array_merge([
            'email' => $email,
            'token' => $token,
            'password' => 'BrandNew1',
            'password_confirmation' => 'BrandNew1',
        ], $overrides);
    }

    public function test_forgot_password_emails_a_frontend_reset_link(): void
    {
        Mail::fake();
        $member = $this->member();

        $this->postJson(self::FORGOT, ['email' => 'ada.obi@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(PasswordResetLinkMail::class, function (PasswordResetLinkMail $mail) use ($member): bool {
            $base = rtrim((string) config('iconic.frontend.url'), '/');
            $path = '/'.ltrim((string) config('iconic.frontend.password_reset_path'), '/');

            return $mail->hasTo($member->email)
                && str_starts_with($mail->resetUrl, $base.$path.'?')
                && str_contains($mail->resetUrl, 'token=')
                && str_contains($mail->resetUrl, 'email=ada.obi%40example.com');
        });

        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_forgot_password_normalises_email_case(): void
    {
        Mail::fake();
        $this->member();

        $this->postJson(self::FORGOT, ['email' => '  ADA.OBI@EXAMPLE.COM  '])->assertOk();

        Mail::assertSent(PasswordResetLinkMail::class);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'ada.obi@example.com']);
    }

    public function test_forgot_password_does_not_reveal_unknown_email(): void
    {
        Mail::fake();

        $this->postJson(self::FORGOT, ['email' => 'ghost@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'If the email is registered, a password reset link has been sent.');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_forgot_password_validates_email(): void
    {
        Mail::fake();

        $this->postJson(self::FORGOT, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->postJson(self::FORGOT, ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_member_can_reset_password_with_valid_token(): void
    {
        Mail::fake();
        $member = $this->member();

        $this->requestResetLink($member->email);
        $token = $this->tokenFromMail();

        $member->createToken('phone');
        $member->createToken('tablet');
        $this->assertSame(2, $member->tokens()->count());

        $this->postJson(self::RESET, $this->resetPayload($member->email, $token))
            ->assertOk()
            ->assertJsonPath('success', true);

        $member->refresh();
        $this->assertTrue(Hash::check('BrandNew1', (string) $member->password));
        $this->assertSame(0, $member->tokens()->count());
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'password.reset',
            'auditable_id' => $member->id,
        ]);
    }

    public function test_first_password_before_any_sign_in_does_not_pause_withdrawals(): void
    {
        Mail::fake();
        $member = $this->member();
        $member->forceFill(['last_login_at' => null])->save();

        $this->requestResetLink($member->email);
        $this->postJson(self::RESET, $this->resetPayload($member->email, $this->tokenFromMail()))->assertOk();

        $this->assertNull($member->fresh()->securityHoldEndsAt());
    }

    public function test_resetting_the_password_of_a_signed_in_member_pauses_withdrawals(): void
    {
        Mail::fake();
        $member = $this->member();
        $member->forceFill(['last_login_at' => now()->subDay()])->save();

        $this->requestResetLink($member->email);
        $this->postJson(self::RESET, $this->resetPayload($member->email, $this->tokenFromMail()))->assertOk();

        $this->assertNotNull($member->fresh()->securityHoldEndsAt());
    }

    public function test_reset_token_cannot_be_reused(): void
    {
        Mail::fake();
        $member = $this->member();

        $this->requestResetLink($member->email);
        $token = $this->tokenFromMail();

        $this->postJson(self::RESET, $this->resetPayload($member->email, $token))->assertOk();

        $this->postJson(self::RESET, $this->resetPayload($member->email, $token, [
            'password' => 'AnotherOne1',
            'password_confirmation' => 'AnotherOne1',
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_password_reset_token');

        $this->assertTrue(Hash::check('BrandNew1', (string) $member->refresh()->password));
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        $member = $this->member();

        $this->postJson(self::RESET, $this->resetPayload($member->email, 'not-a-real-token'))
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_password_reset_token');

        $this->assertTrue(Hash::check('Password123', (string) $member->refresh()->password));
    }

    public function test_reset_password_rejects_unknown_email(): void
    {
        $this->postJson(self::RESET, $this->resetPayload('ghost@example.com', 'not-a-real-token'))
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_password_reset_token');
    }

    public function test_reset_password_enforces_password_policy(): void
    {
        Mail::fake();
        $member = $this->member();

        $this->requestResetLink($member->email);
        $token = $this->tokenFromMail();

        foreach (['short1A', 'alllowercase1', 'ALLUPPERCASE1', 'NoNumbersHere'] as $weakPassword) {
            $this->postJson(self::RESET, $this->resetPayload($member->email, $token, [
                'password' => $weakPassword,
                'password_confirmation' => $weakPassword,
            ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');
        }

        $this->assertTrue(Hash::check('Password123', (string) $member->refresh()->password));
    }

    public function test_reset_password_requires_confirmation(): void
    {
        Mail::fake();
        $member = $this->member();

        $this->requestResetLink($member->email);
        $token = $this->tokenFromMail();

        $this->postJson(self::RESET, [
            'email' => $member->email,
            'token' => $token,
            'password' => 'BrandNew1',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_reset_password_requires_all_fields(): void
    {
        $this->postJson(self::RESET, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'token', 'password']);
    }
}
