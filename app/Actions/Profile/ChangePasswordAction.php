<?php

declare(strict_types=1);

namespace App\Actions\Profile;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class ChangePasswordAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * Updates the password and signs the account out of every other session,
     * keeping the token that made the request valid.
     */
    public function execute(User $user, string $newPassword): User
    {
        return DB::transaction(function () use ($user, $newPassword): User {
            $user->forceFill(['password' => $newPassword])->save();
            $user->markSecurityChange();

            $currentToken = $user->currentAccessToken();
            $tokens = $user->tokens();

            if ($currentToken instanceof PersonalAccessToken) {
                $tokens->whereKeyNot($currentToken->getKey());
            }

            $tokens->delete();

            $this->auditLogger->log(
                actor: $user,
                action: 'password.changed',
                auditable: $user,
            );

            return $user->fresh();
        });
    }
}
