<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Payments\PaymentGateway;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\PaystackPaymentGateway;
use App\Services\SavingsLockDays;
use App\Support\Roles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, PaystackPaymentGateway::class);
        $this->app->scoped(SavingsLockDays::class);
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Gate::before(function (User $user, string $ability): ?bool {
            return $user->hasRole(Roles::SUPER_ADMIN) ? true : null;
        });
    }
}
