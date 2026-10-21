<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Gender;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => strtoupper(Str::random(6)),
            'user_type' => UserType::MEMBER,
            'status' => UserStatus::ACTIVE,
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'dob' => fake()->dateTimeBetween('-60 years', '-18 years')->format('Y-m-d'),
            'gender' => fake()->randomElement([Gender::MALE, Gender::FEMALE]),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+23480'.fake()->unique()->numerify('########'),
            'email_verified_at' => now(),
            'state_of_residence' => 'Lagos',
            'residential_address' => fake()->streetAddress(),
            'how_heard_about_us' => 'Friend',
            'next_of_kin_name' => fake()->name(),
            'next_of_kin_relationship' => 'Sibling',
            'next_of_kin_phone' => '+23480'.fake()->unique()->numerify('########'),
            'password' => 'Password123',
        ];
    }

    public function member(): static
    {
        return $this->state(fn (): array => [
            'member_id' => strtoupper(Str::random(6)),
            'user_type' => UserType::MEMBER,
            'status' => UserStatus::ACTIVE,
        ]);
    }

    public function staff(): static
    {
        return $this->state(fn (): array => [
            'member_id' => null,
            'user_type' => UserType::STAFF,
            'status' => UserStatus::ACTIVE,
        ]);
    }

    public function pendingApproval(): static
    {
        return $this->state(fn (): array => [
            'status' => UserStatus::PENDING_APPROVAL,
        ]);
    }

    public function pendingEmailVerification(): static
    {
        return $this->state(fn (): array => [
            'member_id' => strtoupper(Str::random(6)),
            'status' => UserStatus::PENDING_EMAIL_VERIFICATION,
            'email_verified_at' => null,
            'password' => null,
        ]);
    }
}
