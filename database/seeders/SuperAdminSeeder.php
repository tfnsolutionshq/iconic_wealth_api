<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use App\Services\PhoneNumberNormalizer;
use App\Support\Roles;
use Illuminate\Database\Seeder;

class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('iconic.super_admin.email');
        $password = config('iconic.super_admin.password');

        if (empty($email) || empty($password)) {
            $this->command?->warn(
                'Super admin was not seeded. Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD in your .env file.'
            );

            return;
        }

        $phone = (string) config('iconic.super_admin.phone');

        if ($phone === '') {
            $phone = '+2348000000000';
        }

        $phone = app(PhoneNumberNormalizer::class)->normalize($phone);

        $user = User::query()->updateOrCreate(
            ['email' => strtolower((string) $email)],
            [
                'user_type' => UserType::STAFF,
                'status' => UserStatus::ACTIVE,
                'first_name' => (string) config('iconic.super_admin.first_name', 'Super'),
                'last_name' => (string) config('iconic.super_admin.last_name', 'Admin'),
                'phone' => $phone,
                'email_verified_at' => now(),
                'password' => (string) $password,
                'member_id' => null,
            ]
        );

        $user->syncRoles([Roles::SUPER_ADMIN]);
    }
}
