<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\DataTransferObjects\Auth\ResetPasswordData;
use App\Exceptions\InvalidPasswordResetTokenException;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Symfony\Component\HttpFoundation\Response;

final class ResetPasswordAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(ResetPasswordData $data): void
    {
        $status = Password::broker()->reset(
            [
                'email' => $data->email,
                'password' => $data->password,
                'token' => $data->token,
            ],
            function (User $user, string $password): void {
                $this->resetUserPassword($user, $password);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw new InvalidPasswordResetTokenException();
        }
    }

    private function resetUserPassword(User $user, string $password): void
    {
        abort_unless(
            $user->isActive(),
            Response::HTTP_FORBIDDEN,
            'Your account is not active. Please contact support.'
        );

        DB::transaction(function () use ($user, $password): void {
            $user->forceFill(['password' => $password])->save();

            // Setting a first password before ever signing in is activation, not a change
            if ($user->last_login_at !== null) {
                $user->markSecurityChange();
            }

            // The account may have been compromised, so every existing session
            // is invalidated and the member must sign in again.
            $user->tokens()->delete();

            $this->auditLogger->log(
                actor: $user,
                action: 'password.reset',
                auditable: $user,
            );
        });
    }
}
