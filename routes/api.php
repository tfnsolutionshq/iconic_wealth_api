<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\WalletWithdrawalController;
use App\Http\Controllers\Api\V1\Activity\ActivityController;
use App\Http\Controllers\Api\V1\Admin\MemberController;
use App\Http\Controllers\Api\V1\Admin\PayoutAccountChangeRequestController as AdminPayoutAccountChangeRequestController;
use App\Http\Controllers\Api\V1\Admin\SavingsSettingChangeRequestController;
use App\Http\Controllers\Api\V1\Admin\StaffController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\MemberRegistrationController;
use App\Http\Controllers\Api\V1\Payments\PaystackWebhookController;
use App\Http\Controllers\Api\V1\Payout\PayoutAccountController;
use App\Http\Controllers\Api\V1\Profile\ProfileController;
use App\Http\Controllers\Api\V1\Savings\SavingsAccountController;
use App\Http\Controllers\Api\V1\Savings\SavingsSettingsController;
use App\Http\Controllers\Api\V1\Wallet\WalletController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('member/register', [MemberRegistrationController::class, 'register'])
            ->middleware('throttle:6,1')
            ->name('auth.member.register');

        Route::post('member/register/verify-email', [MemberRegistrationController::class, 'verifyEmail'])
            ->middleware('throttle:10,1')
            ->name('auth.member.verify-email');

        Route::post('member/register/resend-code', [MemberRegistrationController::class, 'resendCode'])
            ->middleware('throttle:3,1')
            ->name('auth.member.resend-code');

        Route::post('member/register/complete', [MemberRegistrationController::class, 'complete'])
            ->middleware(['auth:sanctum', 'throttle:6,1'])
            ->name('auth.member.complete-registration');

        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:5,1')
            ->name('auth.login');

        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
            ->middleware('throttle:5,1')
            ->name('auth.password.forgot');

        Route::post('reset-password', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:6,1')
            ->name('auth.password.reset');
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::put('profile/password', [ProfileController::class, 'changePassword'])->name('profile.change-password');

        Route::prefix('savings')->group(function (): void {
            Route::get('settings', [SavingsSettingsController::class, 'index'])->name('savings.settings.index');

            Route::get('/', [SavingsAccountController::class, 'index'])->name('savings.summary');
            Route::get('months', [SavingsAccountController::class, 'months'])->name('savings.months.index');
            Route::post('target', [SavingsAccountController::class, 'setTarget'])->name('savings.target.set');
            Route::post('months/{savingsMonth}/lock', [SavingsAccountController::class, 'lock'])->name('savings.months.lock');
            Route::get('contributions', [SavingsAccountController::class, 'contributions'])->name('savings.contributions.index');
            Route::post('contributions', [SavingsAccountController::class, 'contribute'])->name('savings.contributions.store');
            Route::post('contributions/{reference}/verify', [SavingsAccountController::class, 'verify'])
                ->where('reference', '[A-Za-z0-9\-]+')
                ->name('savings.contributions.verify');
        });

        Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');

        Route::prefix('wallet')->group(function (): void {
            Route::get('/', [WalletController::class, 'index'])->name('wallet.index');
            Route::post('fund', [WalletController::class, 'fund'])->name('wallet.fund');
            Route::post('fund/{reference}/verify', [WalletController::class, 'verify'])
                ->where('reference', '[A-Za-z0-9\-]+')
                ->name('wallet.fund.verify');
            Route::post('withdraw', [WalletController::class, 'withdraw'])->name('wallet.withdraw');
            Route::get('transactions', [WalletController::class, 'transactions'])->name('wallet.transactions.index');
        });

        Route::prefix('payout-account')->group(function (): void {
            Route::get('/', [PayoutAccountController::class, 'show'])->name('payout-account.show');
            Route::get('banks', [PayoutAccountController::class, 'banks'])->name('payout-account.banks');
            Route::post('verify', [PayoutAccountController::class, 'verify'])->name('payout-account.verify');
            Route::post('/', [PayoutAccountController::class, 'setup'])->name('payout-account.setup');
            Route::get('change-requests', [PayoutAccountController::class, 'changeRequests'])->name('payout-account.change-requests.index');
            Route::post('change-requests', [PayoutAccountController::class, 'requestChange'])->name('payout-account.change-requests.store');
        });
    });

    Route::post('webhooks/paystack', PaystackWebhookController::class)
        ->middleware('paystack.signature')
        ->name('webhooks.paystack');

    Route::prefix('admin')
        ->middleware(['auth:sanctum', 'active', 'staff'])
        ->group(function (): void {
            Route::prefix('wallet-withdrawals')->group(function (): void {
                Route::get('/', [WalletWithdrawalController::class, 'index'])->name('admin.wallet-withdrawals.index');
                Route::post('{withdrawal}/approve', [WalletWithdrawalController::class, 'approve'])->name('admin.wallet-withdrawals.approve');
                Route::post('{withdrawal}/reject', [WalletWithdrawalController::class, 'reject'])->name('admin.wallet-withdrawals.reject');
            });

            Route::get('members', [MemberController::class, 'index'])->name('admin.members.index');
            Route::get('members/{member}', [MemberController::class, 'show'])->name('admin.members.show');
            Route::post('members/{member}/approve', [MemberController::class, 'approve'])->name('admin.members.approve');
            Route::post('members/{member}/reject', [MemberController::class, 'reject'])->name('admin.members.reject');
            Route::post('members/{member}/suspend', [MemberController::class, 'suspend'])->name('admin.members.suspend');

            Route::get('staff', [StaffController::class, 'index'])->name('admin.staff.index');
            Route::post('staff', [StaffController::class, 'store'])->name('admin.staff.store');
            Route::patch('staff/{staff}/role', [StaffController::class, 'assignRole'])->name('admin.staff.assign-role');

            Route::get('savings-settings/change-requests', [SavingsSettingChangeRequestController::class, 'index'])
                ->name('admin.savings-settings.index');
            Route::post('savings-settings/change-requests', [SavingsSettingChangeRequestController::class, 'store'])
                ->name('admin.savings-settings.store');
            Route::post('savings-settings/change-requests/{changeRequest}/approve', [SavingsSettingChangeRequestController::class, 'approve'])
                ->name('admin.savings-settings.approve');
            Route::post('savings-settings/change-requests/{changeRequest}/reject', [SavingsSettingChangeRequestController::class, 'reject'])
                ->name('admin.savings-settings.reject');

            Route::prefix('payout-accounts')->group(function (): void {
                Route::get('change-requests', [AdminPayoutAccountChangeRequestController::class, 'index'])
                    ->name('admin.payout-accounts.change-requests.index');
                Route::get('change-requests/{changeRequest}', [AdminPayoutAccountChangeRequestController::class, 'show'])
                    ->name('admin.payout-accounts.change-requests.show');
                Route::post('change-requests/{changeRequest}/approve', [AdminPayoutAccountChangeRequestController::class, 'approve'])
                    ->name('admin.payout-accounts.change-requests.approve');
                Route::post('change-requests/{changeRequest}/reject', [AdminPayoutAccountChangeRequestController::class, 'reject'])
                    ->name('admin.payout-accounts.change-requests.reject');
            });
        });
});
