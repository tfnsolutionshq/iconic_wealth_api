<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\UserStatus;
use App\Exceptions\AccountNotActiveException;
use App\Models\User;
use App\Services\PhoneNumberNormalizer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class LoginAction
{
    public function __construct(
        private readonly PhoneNumberNormalizer $phones,
    ) {
    }

    /**
     * @return array{user: User, token: string}
     */
    public function execute(string $login, string $password, ?string $deviceName = null): array
    {
        $user = $this->findUser($login);

        if ($user === null || $user->password === null || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->status !== UserStatus::ACTIVE) {
            throw AccountNotActiveException::forStatus($user->status);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $token = $user->createToken($deviceName ?: 'auth-token', ['*'])->plainTextToken;

        return [
            'user' => $user->fresh(),
            'token' => $token,
        ];
    }

    private function findUser(string $login): ?User
    {
        $login = trim($login);

        if (filter_var($login, FILTER_VALIDATE_EMAIL) !== false) {
            return User::query()->where('email', strtolower($login))->first();
        }

        if ($this->phones->isValid($login)) {
            return User::query()->where('phone', $this->phones->normalize($login))->first();
        }

        return null;
    }
}
