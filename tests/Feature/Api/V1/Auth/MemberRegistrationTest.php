<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Auth;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Mail\MemberVerificationCodeMail;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MemberRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private const REGISTER = '/api/v1/auth/member/register';

    private const VERIFY = '/api/v1/auth/member/register/verify-email';

    private const RESEND = '/api/v1/auth/member/register/resend-code';

    private const COMPLETE = '/api/v1/auth/member/register/complete';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function phaseOnePayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ada',
            'last_name' => 'Obi',
            'dob' => '1995-05-10',
            'gender' => 'female',
            'email' => 'ada.obi@example.com',
            'phone' => '08031234567',
            'state_of_residence' => 'Lagos',
            'residential_address' => '12 Marina Road, Lagos Island',
            'how_heard_about_us' => 'Friend',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function phaseTwoPayload(array $overrides = []): array
    {
        return array_merge([
            'next_of_kin_name' => 'John Obi',
            'relationship' => 'Brother',
            'next_of_kin_phone' => '08098765432',
            'password' => 'Password1',
            'password_confirmation' => 'Password1',
        ], $overrides);
    }

    private function latestVerificationCode(): string
    {
        $code = null;

        Mail::assertSent(MemberVerificationCodeMail::class, function (MemberVerificationCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        return (string) $code;
    }

    private function startRegistration(string $email = 'ada.obi@example.com'): void
    {
        $this->postJson(self::REGISTER, $this->phaseOnePayload(['email' => $email]))
            ->assertCreated();
    }

    /**
     * @return array{token: string, user: User}
     */
    private function registerAndVerify(): array
    {
        $this->startRegistration();

        $response = $this->postJson(self::VERIFY, [
            'email' => 'ada.obi@example.com',
            'code' => $this->latestVerificationCode(),
        ])->assertOk();

        return [
            'token' => (string) $response->json('data.token'),
            'user' => User::query()->where('email', 'ada.obi@example.com')->firstOrFail(),
        ];
    }

    public function test_member_can_start_registration(): void
    {
        Mail::fake();

        $response = $this->postJson(self::REGISTER, $this->phaseOnePayload());

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.user_type', UserType::MEMBER->value)
            ->assertJsonPath('data.user.status', UserStatus::PENDING_EMAIL_VERIFICATION->value)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'member_id', 'first_name', 'last_name', 'email', 'phone', 'status'],
                    'verification' => ['expires_at', 'resend_available_in_seconds'],
                ],
                'errors',
                'meta',
            ]);

        $this->assertMatchesRegularExpression(self::UUID_PATTERN, (string) $response->json('data.user.id'));

        $user = User::query()->where('email', 'ada.obi@example.com')->firstOrFail();
        $this->assertSame(UserStatus::PENDING_EMAIL_VERIFICATION, $user->status);
        $this->assertSame(UserType::MEMBER, $user->user_type);
        $this->assertNull($user->password);
        $this->assertSame(6, strlen((string) $user->member_id));
        $this->assertSame('+2348031234567', $user->phone);
        $this->assertSame([Roles::MEMBER], $user->getRoleNames()->all());

        $this->assertDatabaseCount('email_verification_codes', 1);

        Mail::assertSent(MemberVerificationCodeMail::class);
    }

    public function test_registration_requires_all_phase_one_fields(): void
    {
        Mail::fake();

        $this->postJson(self::REGISTER, [])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors([
                'first_name',
                'last_name',
                'dob',
                'gender',
                'email',
                'phone',
                'state_of_residence',
                'residential_address',
                'how_heard_about_us',
            ]);
    }

    public function test_member_must_be_at_least_eighteen(): void
    {
        Mail::fake();

        $this->postJson(self::REGISTER, $this->phaseOnePayload([
            'dob' => now()->subYears(17)->toDateString(),
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('dob');
    }

    public function test_registration_rejects_duplicate_email_and_phone(): void
    {
        Mail::fake();

        User::factory()->create([
            'email' => 'ada.obi@example.com',
            'phone' => '+2348031234567',
        ]);

        $this->postJson(self::REGISTER, $this->phaseOnePayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'phone']);
    }

    public function test_registration_rejects_unknown_state_of_residence(): void
    {
        Mail::fake();

        $this->postJson(self::REGISTER, $this->phaseOnePayload([
            'state_of_residence' => 'Atlantis',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('state_of_residence');
    }

    public function test_registration_records_referrer_by_member_id(): void
    {
        Mail::fake();

        $referrer = User::factory()->member()->create(['member_id' => 'AB12CD']);

        $this->postJson(self::REGISTER, $this->phaseOnePayload(['referred_by' => 'ab12cd']))
            ->assertCreated();

        $member = User::query()->where('email', 'ada.obi@example.com')->firstOrFail();
        $this->assertSame($referrer->id, $member->referred_by_id);
    }

    public function test_registration_rejects_unknown_referrer(): void
    {
        Mail::fake();

        $this->postJson(self::REGISTER, $this->phaseOnePayload(['referred_by' => 'ZZZZZZ']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('referred_by');
    }

    public function test_member_can_verify_email_with_code(): void
    {
        Mail::fake();
        $this->startRegistration();

        $response = $this->postJson(self::VERIFY, [
            'email' => 'ada.obi@example.com',
            'code' => $this->latestVerificationCode(),
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.status', UserStatus::PENDING_PROFILE_COMPLETION->value)
            ->assertJsonStructure(['data' => ['user', 'token', 'token_type', 'expires_at']]);

        $user = User::query()->where('email', 'ada.obi@example.com')->firstOrFail();
        $this->assertSame(UserStatus::PENDING_PROFILE_COMPLETION, $user->status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_email_verification_rejects_invalid_code(): void
    {
        Mail::fake();
        $this->startRegistration();

        $code = $this->latestVerificationCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson(self::VERIFY, ['email' => 'ada.obi@example.com', 'code' => $wrong])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_verification_code');

        $this->assertSame(
            UserStatus::PENDING_EMAIL_VERIFICATION,
            User::query()->where('email', 'ada.obi@example.com')->firstOrFail()->status
        );
    }

    public function test_email_verification_rejects_expired_code(): void
    {
        Mail::fake();
        $this->startRegistration();

        $code = $this->latestVerificationCode();

        $this->travel(11)->minutes();

        $this->postJson(self::VERIFY, ['email' => 'ada.obi@example.com', 'code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'verification_code_expired');
    }

    public function test_email_verification_locks_after_too_many_attempts(): void
    {
        Mail::fake();
        $this->startRegistration();

        $code = $this->latestVerificationCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $response = null;

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $response = $this->postJson(self::VERIFY, ['email' => 'ada.obi@example.com', 'code' => $wrong]);
        }

        $response->assertStatus(429)
            ->assertJsonPath('errors.code.0', 'too_many_verification_attempts');
    }

    public function test_email_verification_rejects_unknown_email(): void
    {
        $this->postJson(self::VERIFY, ['email' => 'ghost@example.com', 'code' => '123456'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'invalid_verification_code');
    }

    public function test_resend_is_throttled_within_cooldown(): void
    {
        Mail::fake();
        $this->startRegistration();

        $this->postJson(self::RESEND, ['email' => 'ada.obi@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('errors.code.0', 'verification_code_throttled');
    }

    public function test_member_can_resend_code_after_cooldown(): void
    {
        Mail::fake();
        $this->startRegistration();

        $this->travel(61)->seconds();

        $this->postJson(self::RESEND, ['email' => 'ada.obi@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Mail::assertSent(MemberVerificationCodeMail::class, 2);
    }

    public function test_resend_does_not_reveal_unknown_email(): void
    {
        $this->postJson(self::RESEND, ['email' => 'ghost@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_member_can_complete_profile_and_password(): void
    {
        Mail::fake();
        $result = $this->registerAndVerify();

        $response = $this->withHeader('Authorization', 'Bearer '.$result['token'])
            ->postJson(self::COMPLETE, $this->phaseTwoPayload());

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.status', UserStatus::PENDING_APPROVAL->value);

        $user = $result['user']->refresh();
        $this->assertSame(UserStatus::PENDING_APPROVAL, $user->status);
        $this->assertNotNull($user->password);
        $this->assertTrue(Hash::check('Password1', (string) $user->password));
        $this->assertSame('John Obi', $user->next_of_kin_name);
        $this->assertSame('Brother', $user->next_of_kin_relationship);
        $this->assertSame('+2348098765432', $user->next_of_kin_phone);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_completion_enforces_password_policy(): void
    {
        Mail::fake();
        $result = $this->registerAndVerify();

        foreach (['short1A', 'alllowercase1', 'ALLUPPERCASE1', 'NoNumbersHere'] as $weakPassword) {
            $this->withHeader('Authorization', 'Bearer '.$result['token'])
                ->postJson(self::COMPLETE, $this->phaseTwoPayload([
                    'password' => $weakPassword,
                    'password_confirmation' => $weakPassword,
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');
        }

        $this->assertSame(
            UserStatus::PENDING_PROFILE_COMPLETION,
            $result['user']->refresh()->status
        );
    }

    public function test_completion_requires_authentication(): void
    {
        $this->postJson(self::COMPLETE, $this->phaseTwoPayload())
            ->assertStatus(401);
    }

    public function test_completion_is_forbidden_out_of_sequence(): void
    {
        $member = User::factory()->member()->create();
        $token = $member->createToken('test-token', ['*'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson(self::COMPLETE, $this->phaseTwoPayload())
            ->assertStatus(403);
    }

    public function test_end_to_end_registration_and_approval(): void
    {
        Mail::fake();

        $this->startRegistration();

        $verify = $this->postJson(self::VERIFY, [
            'email' => 'ada.obi@example.com',
            'code' => $this->latestVerificationCode(),
        ])->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$verify->json('data.token'))
            ->postJson(self::COMPLETE, $this->phaseTwoPayload())
            ->assertOk()
            ->assertJsonPath('data.user.status', UserStatus::PENDING_APPROVAL->value);

        $admin = User::factory()->staff()->create();
        $admin->syncRoles([Roles::ADMIN]);
        $adminToken = $admin->createToken('admin-token', ['*'])->plainTextToken;

        $member = User::query()->where('email', 'ada.obi@example.com')->firstOrFail();

        // Sanctum's RequestGuard caches the resolved user for the life of the
        // application container. Reset the guards so the admin request is
        // authenticated from the freshly issued admin token instead of the
        // member resolved by the earlier registration step.
        Auth::forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->postJson("/api/v1/admin/members/{$member->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', UserStatus::ACTIVE->value);

        $this->assertSame(UserStatus::ACTIVE, $member->refresh()->status);
    }
}
