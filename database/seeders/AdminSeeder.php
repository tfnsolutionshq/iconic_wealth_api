<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use App\Services\PhoneNumberNormalizer;
use App\Support\Roles;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $admins = config('iconic.admins', []);

        if (empty($admins)) {
            $this->command?->warn('No admin accounts configured. Set the ADMIN_ONE_* / ADMIN_TWO_* variables in your .env file.');

            return;
        }

        $phones = app(PhoneNumberNormalizer::class);

        foreach ($admins as $index => $admin) {
            $email = $admin['email'] ?? null;
            $password = $admin['password'] ?? null;

            if (empty($email) || empty($password)) {
                $this->command?->warn(sprintf('Admin #%d was not seeded. An email and password are required.', $index + 1));

                continue;
            }

            $user = User::query()->updateOrCreate(
                ['email' => strtolower((string) $email)],
                [
                    'user_type' => UserType::STAFF,
                    'status' => UserStatus::ACTIVE,
                    'first_name' => (string) ($admin['first_name'] ?? 'Admin'),
                    'last_name' => (string) ($admin['last_name'] ?? 'User'),
                    'phone' => $phones->normalize((string) ($admin['phone'] ?? sprintf('+234800000%04d', $index + 1))),
                    'email_verified_at' => now(),
                    'password' => (string) $password,
                    'member_id' => null,
                ]
            );

            $user->syncRoles([Roles::ADMIN]);

            $this->command?->info(sprintf('Admin account ready: %s', $user->email));
        }
    }
}
