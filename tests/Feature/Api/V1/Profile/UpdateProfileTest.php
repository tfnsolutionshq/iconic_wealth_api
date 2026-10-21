<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1\Profile;

use App\Models\User;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateProfileTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = '/api/v1/profile';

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

    public function test_member_can_update_editable_profile_fields(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, [
                'state_of_residence' => 'Kano',
                'residential_address' => '1 Unity Close, Kano',
                'next_of_kin_name' => 'Jane Doe',
                'relationship' => 'Sister',
                'next_of_kin_phone' => '08031234567',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.state_of_residence', 'Kano')
            ->assertJsonPath('data.next_of_kin.name', 'Jane Doe')
            ->assertJsonPath('data.next_of_kin.relationship', 'Sister')
            ->assertJsonPath('data.next_of_kin.phone', '+2348031234567');

        $member->refresh();
        $this->assertSame('Kano', $member->state_of_residence);
        $this->assertSame('1 Unity Close, Kano', $member->residential_address);
        $this->assertSame('Jane Doe', $member->next_of_kin_name);
        $this->assertSame('Sister', $member->next_of_kin_relationship);
        $this->assertSame('+2348031234567', $member->next_of_kin_phone);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $member->id,
            'action' => 'profile.updated',
            'auditable_id' => $member->id,
        ]);
    }

    public function test_partial_update_only_changes_provided_fields(): void
    {
        $member = $this->member();
        $originalAddress = $member->residential_address;
        $originalKin = $member->next_of_kin_name;

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, ['state_of_residence' => 'Oyo'])
            ->assertOk()
            ->assertJsonPath('data.state_of_residence', 'Oyo');

        $member->refresh();
        $this->assertSame('Oyo', $member->state_of_residence);
        $this->assertSame($originalAddress, $member->residential_address);
        $this->assertSame($originalKin, $member->next_of_kin_name);
    }

    public function test_locked_identity_fields_cannot_be_changed(): void
    {
        $member = $this->member();

        $locked = [
            'first_name' => 'Changed',
            'last_name' => 'Changed',
            'email' => 'changed@example.com',
            'phone' => '08099887766',
            'dob' => '1990-01-01',
            'gender' => 'male',
            'how_heard_about_us' => 'Twitter',
            'referred_by' => 'ZZZZZZ',
            'member_id' => 'ZZZZZZ',
        ];

        foreach ($locked as $field => $value) {
            $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
                ->patchJson(self::PROFILE, [$field => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_locked_fields_preserve_original_values(): void
    {
        $member = $this->member();
        $originalEmail = $member->email;
        $originalPhone = $member->phone;
        $originalFirstName = $member->first_name;

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, [
                'email' => 'hacked@example.com',
                'phone' => '08099887766',
                'first_name' => 'Hacked',
            ])
            ->assertStatus(422);

        $member->refresh();
        $this->assertSame($originalEmail, $member->email);
        $this->assertSame($originalPhone, $member->phone);
        $this->assertSame($originalFirstName, $member->first_name);
    }

    public function test_update_rejects_unknown_state_of_residence(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, ['state_of_residence' => 'Atlantis'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('state_of_residence');
    }

    public function test_update_rejects_invalid_next_of_kin_phone(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, ['next_of_kin_phone' => '12345'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('next_of_kin_phone');
    }

    public function test_empty_payload_returns_current_profile(): void
    {
        $member = $this->member();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, [])
            ->assertOk()
            ->assertJsonPath('data.id', $member->id)
            ->assertJsonPath('data.email', $member->email);
    }

    public function test_profile_update_requires_authentication(): void
    {
        $this->patchJson(self::PROFILE, ['state_of_residence' => 'Lagos'])
            ->assertStatus(401);
    }

    public function test_member_without_permission_cannot_update_profile(): void
    {
        $member = User::factory()->member()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($member))
            ->patchJson(self::PROFILE, ['state_of_residence' => 'Lagos'])
            ->assertStatus(403);
    }
}
