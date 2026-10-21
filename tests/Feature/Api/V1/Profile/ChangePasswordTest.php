<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Profile;

use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = '/api/v1/profile/password';

    private const ME = '/api/v1/auth/me';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function member(): User
    {
        $member = User::factory()->member()->create();
        $member->assignRole(Roles::MEMBER);

        return $member;
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test-token', ['*'])->plainTextToken;
    }

    /**
     * @return array<string, string>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'current_password' => 'Password123',
            'password' => 'BrandNew1',
            'password_confirmation' => 'BrandNew1',
        ], $overrides);
    }

    public function test_member_can_change_password(): void
    {
        $member = $this->member();
        $token = $this->tokenFor($member);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson(self::PASSWORD, $this->payload())
            ->assertOk()
            ->assertJsonPath('success', true);

        $member->refresh();
        $this->assertTrue(Hash::check('BrandNew1', (string) $member->password));
        $this->assertSame(1, $member->tokens()->count());

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'password.changed',
            'auditable_id' => $member->id,
        ]);
    }

    public function test_current_session_survives_password_change(): void
    {
        $member = $this->member();
        $token = $this->tokenFor($member);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->putJson(self::PASSWORD, $this->payload())
            ->assertOk();

        Auth::forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson(self::ME)
            ->assertOk()
            ->assertJsonPath('data.id', $member->id);
    }

    public function test_password_change_revokes_other_sessions(): void
    {
        $member = $this->member();
        $currentToken = $this->tokenFor($member);
        $otherToken = $member->createToken('phone')->plainTextToken;
        $anotherToken = $member->createToken('tablet')->plainTextToken;

        $this->assertSame(3, $member->tokens()->count());

        $this->withHeader('Authorization', 'Bearer '.$currentToken)
            ->putJson(self::PASSWORD, $this->payload())
            ->assertOk();

        $this->assertSame(1, $member->tokens()->count());
        $this->assertNotNull(PersonalAccessToken::findToken($currentToken));
        $this->assertNull(PersonalAccessToken::findToken($otherToken));
        $this->assertNull(PersonalAccessToken::findToken($anotherToken));
    }

    public function test_password_change_rejects_wrong_current_password(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->putJson(self::PASSWORD, $this->payload(['current_password' => 'WrongPass1']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check('Password123', (string) $member->refresh()->password));
    }

    public function test_password_change_enforces_password_policy(): void
    {
        $member = $this->member();

        foreach (['short1A', 'alllowercase1', 'ALLUPPERCASE1', 'NoNumbersHere'] as $weakPassword) {
            $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
                ->putJson(self::PASSWORD, $this->payload([
                    'password' => $weakPassword,
                    'password_confirmation' => $weakPassword,
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('password');
        }
    }

    public function test_password_change_requires_confirmation(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->putJson(self::PASSWORD, [
                'current_password' => 'Password123',
                'password' => 'BrandNew1',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_password_change_requires_authentication(): void
    {
        $this->putJson(self::PASSWORD, $this->payload())->assertStatus(401);
    }

    public function test_member_without_permission_cannot_change_password(): void
    {
        $member = User::factory()->member()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->putJson(self::PASSWORD, $this->payload())
            ->assertStatus(403);
    }
}
