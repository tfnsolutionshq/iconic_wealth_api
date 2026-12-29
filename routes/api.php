<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\ContactSubmissionController;
use App\Http\Controllers\Api\V1\Admin\BankTransferController as AdminBankTransferController;
use App\Http\Controllers\Api\V1\Savings\BankTransferController;
use App\Http\Controllers\Api\V1\Admin\BankController;
use App\Http\Controllers\Api\V1\Admin\InterestConfigController;
use App\Http\Controllers\Api\V1\Admin\PaystackBalanceController;
use App\Http\Controllers\Api\V1\Admin\InterestPayoutController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\ReferralDashboardController;
use App\Http\Controllers\Api\V1\Admin\ReportController;
use App\Http\Controllers\Api\V1\Admin\TestimonialController;
use App\Http\Controllers\Api\V1\Public\ContactFormController;
use App\Http\Controllers\Api\V1\Public\TestimonialController as PublicTestimonialController;
use App\Http\Controllers\Api\V1\Admin\RoleController;
use App\Http\Controllers\Api\V1\Admin\RolePermissionController;
use App\Http\Controllers\Api\V1\Admin\ContributionExtremesController;
use App\Http\Controllers\Api\V1\Admin\SavingsCycleController;
use App\Http\Controllers\Api\V1\Admin\SavingsDashboardController;
use App\Http\Controllers\Api\V1\Admin\TransactionController;
use App\Http\Controllers\Api\V1\Admin\WalletWithdrawalController;
use App\Http\Controllers\Api\V1\Activity\ActivityController;
use App\Http\Controllers\Api\V1\Admin\AnnouncementController;
use App\Http\Controllers\Api\V1\Admin\MemberController;
use App\Http\Controllers\Api\V1\Admin\NotificationSettingController;
use App\Http\Controllers\Api\V1\Admin\PayoutAccountChangeRequestController as AdminPayoutAccountChangeRequestController;
use App\Http\Controllers\Api\V1\Admin\SavingsSettingChangeRequestController;
use App\Http\Controllers\Api\V1\Admin\StaffController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\MemberRegistrationController;
use App\Http\Controllers\Api\V1\Notifications\NotificationController;
use App\Http\Controllers\Api\V1\Payments\PaystackCallbackController;
use App\Http\Controllers\Api\V1\Payments\PaystackWebhookController;
use App\Http\Controllers\Api\V1\Payout\PayoutAccountController;
use App\Http\Controllers\Api\V1\Profile\ProfileController;
use App\Http\Controllers\Api\V1\Savings\SavingsAccountController;
use App\Http\Controllers\Api\V1\Savings\SavingsSettingsController;
use App\Http\Controllers\Api\V1\Wallet\WalletController;
use App\Http\Controllers\Api\V1\Wallet\WithdrawalController;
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

            // A contribution paid by bank transfer (method "bank_transfer" on the store route above)
            Route::post('contributions/{reference}/paid', [SavingsAccountController::class, 'markPaid'])
                ->where('reference', '[A-Za-z0-9\-]+')
                ->middleware('throttle:30,1,bank-transfer-paid')
                ->name('savings.contributions.paid');
            Route::post('contributions/{reference}/cancel', [SavingsAccountController::class, 'cancelTransfer'])
                ->where('reference', '[A-Za-z0-9\-]+')
                ->middleware('throttle:30,1,bank-transfer-cancel')
                ->name('savings.contributions.cancel');

            // The standalone bank-transfer endpoints: kept, but contributions now covers both methods
            Route::prefix('bank-transfers')->group(function (): void {
                // Deprecated: the list is GET savings/contributions. Kept so existing callers keep working.
                Route::get('/', [BankTransferController::class, 'index'])->name('savings.bank-transfers.index');
                Route::post('/', [BankTransferController::class, 'store'])
                    ->middleware('throttle:20,1,bank-transfer-start')
                    ->name('savings.bank-transfers.store');
                Route::post('{payment}/paid', [BankTransferController::class, 'paid'])
                    ->whereUuid('payment')
                    ->middleware('throttle:30,1,bank-transfer-paid')
                    ->name('savings.bank-transfers.paid');
                Route::post('{payment}/cancel', [BankTransferController::class, 'cancel'])
                    ->whereUuid('payment')
                    ->middleware('throttle:30,1,bank-transfer-cancel')
                    ->name('savings.bank-transfers.cancel');
            });
        });

        Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');

        Route::prefix('notifications')->group(function (): void {
            Route::get('/', [NotificationController::class, 'index'])->name('notifications.index');
            Route::post('read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
            Route::post('{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        });

        Route::prefix('wallet')->group(function (): void {
            Route::get('/', [WalletController::class, 'index'])->name('wallet.index');
            Route::post('fund', [WalletController::class, 'fund'])->name('wallet.fund');
            Route::post('fund/{reference}/verify', [WalletController::class, 'verify'])
                ->where('reference', '[A-Za-z0-9\-]+')
                ->name('wallet.fund.verify');
            // The third throttle argument gives each action its own counter
            Route::post('withdraw', [WithdrawalController::class, 'store'])
                ->middleware('throttle:10,1,withdraw')
                ->name('wallet.withdraw');
            Route::get('withdrawals', [WithdrawalController::class, 'index'])->name('wallet.withdrawals.index');
            Route::get('withdrawals/fee', [WithdrawalController::class, 'fee'])->name('wallet.withdrawals.fee');
            Route::post('withdrawals/{withdrawal}/cancel', [WithdrawalController::class, 'cancel'])
                ->middleware('throttle:10,1,withdraw-cancel')
                ->name('wallet.withdrawals.cancel');
            Route::get('transactions', [WalletController::class, 'transactions'])->name('wallet.transactions.index');
        });

        Route::prefix('payout-account')->group(function (): void {
            Route::get('/', [PayoutAccountController::class, 'show'])->name('payout-account.show');
            Route::get('banks', [PayoutAccountController::class, 'banks'])->name('payout-account.banks');
            Route::post('verify', [PayoutAccountController::class, 'verify'])->name('payout-account.verify');
            Route::post('/', [PayoutAccountController::class, 'setup'])
                ->middleware('throttle:10,1,payout-account-setup')
                ->name('payout-account.setup');
            Route::get('change-requests', [PayoutAccountController::class, 'changeRequests'])->name('payout-account.change-requests.index');
            Route::post('change-requests', [PayoutAccountController::class, 'requestChange'])
                ->middleware('throttle:10,1,payout-account-change')
                ->name('payout-account.change-requests.store');
        });
    });

    Route::get('testimonials', [PublicTestimonialController::class, 'index'])->name('testimonials.index');
    Route::post('contact', [ContactFormController::class, 'store'])->middleware('throttle:5,1')->name('contact.store');

    Route::post('webhooks/paystack', PaystackWebhookController::class)
        ->middleware('paystack.signature')
        ->name('webhooks.paystack');

    Route::get('payments/paystack/callback', PaystackCallbackController::class)
        ->name('payments.paystack.callback');

    Route::prefix('admin')
        ->middleware(['auth:sanctum', 'active', 'staff'])
        ->group(function (): void {
                Route::get('dashboard', [DashboardController::class, 'index'])->name('admin.dashboard');
            Route::get('referrals-dashboard', [ReferralDashboardController::class, 'index'])->name('admin.referrals-dashboard');

            Route::prefix('testimonials')->group(function (): void {
                Route::get('/', [TestimonialController::class, 'index'])->name('admin.testimonials.index');
                Route::post('/', [TestimonialController::class, 'store'])->name('admin.testimonials.store');
                Route::patch('{testimonial}', [TestimonialController::class, 'update'])->name('admin.testimonials.update');
                Route::delete('{testimonial}', [TestimonialController::class, 'destroy'])->name('admin.testimonials.destroy');
                Route::post('{testimonial}/publish', [TestimonialController::class, 'publish'])->name('admin.testimonials.publish');
                Route::post('{testimonial}/unpublish', [TestimonialController::class, 'unpublish'])->name('admin.testimonials.unpublish');
                Route::post('{testimonial}/draft', [TestimonialController::class, 'draft'])->name('admin.testimonials.draft');
            });
            Route::get('reports', [ReportController::class, 'index'])->name('admin.reports.index');
            Route::get('savings-dashboard', [SavingsDashboardController::class, 'index'])->name('admin.savings-dashboard');
            Route::get('savings/contribution-extremes', [ContributionExtremesController::class, 'index'])->name('admin.savings.contribution-extremes');
            Route::get('transactions', [TransactionController::class, 'index'])->name('admin.transactions.index');
            Route::get('audit-logs', [AuditLogController::class, 'index'])->name('admin.audit-logs.index');
            Route::get('audit', [AuditLogController::class, 'index'])->name('admin.audit.index');

            Route::get('roles', [RoleController::class, 'index'])->name('admin.roles.index');
            Route::post('roles', [RoleController::class, 'store'])->name('admin.roles.store');
            Route::patch('roles/{role}', [RoleController::class, 'update'])->name('admin.roles.update');
            Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('admin.roles.destroy');
            Route::get('roles/{role}/permissions', [RolePermissionController::class, 'show'])->name('admin.roles.permissions.show');
            Route::post('roles/{role}/permissions', [RolePermissionController::class, 'add'])->name('admin.roles.permissions.add');
            Route::delete('roles/{role}/permissions', [RolePermissionController::class, 'remove'])->name('admin.roles.permissions.remove');

            Route::get('paystack/balance', PaystackBalanceController::class)
                ->middleware('throttle:30,1,paystack-balance')
                ->name('admin.paystack.balance');

            Route::prefix('wallet-withdrawals')->group(function (): void {
                Route::get('/', [WalletWithdrawalController::class, 'index'])->name('admin.wallet-withdrawals.index');
                Route::get('{withdrawal}', [WalletWithdrawalController::class, 'show'])->name('admin.wallet-withdrawals.show');
                Route::post('{withdrawal}/approve', [WalletWithdrawalController::class, 'approve'])
                    ->middleware('throttle:30,1,withdrawal-review')
                    ->name('admin.wallet-withdrawals.approve');
                Route::post('{withdrawal}/reject', [WalletWithdrawalController::class, 'reject'])
                    ->middleware('throttle:30,1,withdrawal-review')
                    ->name('admin.wallet-withdrawals.reject');
                Route::post('{withdrawal}/release-code', [WalletWithdrawalController::class, 'releaseCode'])
                    ->middleware('throttle:6,1,withdrawal-release-code')
                    ->name('admin.wallet-withdrawals.release-code');
                Route::post('{withdrawal}/release', [WalletWithdrawalController::class, 'release'])
                    ->middleware('throttle:10,1,withdrawal-release')
                    ->name('admin.wallet-withdrawals.release');
                Route::post('{withdrawal}/verify', [WalletWithdrawalController::class, 'verify'])
                    ->middleware('throttle:30,1,withdrawal-verify')
                    ->name('admin.wallet-withdrawals.verify');
            });

            Route::prefix('bank-transfers')->group(function (): void {
                Route::get('/', [AdminBankTransferController::class, 'index'])->name('admin.bank-transfers.index');
                Route::post('{payment}/approve', [AdminBankTransferController::class, 'approve'])
                    ->whereUuid('payment')
                    ->middleware('throttle:30,1,bank-transfer-review')
                    ->name('admin.bank-transfers.approve');
                Route::post('{payment}/reject', [AdminBankTransferController::class, 'reject'])
                    ->whereUuid('payment')
                    ->middleware('throttle:30,1,bank-transfer-review')
                    ->name('admin.bank-transfers.reject');
            });

            Route::get('settings/company-bank-account', [AdminBankTransferController::class, 'showAccount'])
                ->name('admin.settings.company-bank-account.show');
            Route::put('settings/company-bank-account', [AdminBankTransferController::class, 'updateAccount'])
                ->middleware('throttle:10,1,company-bank-account')
                ->name('admin.settings.company-bank-account.update');

            Route::get('members', [MemberController::class, 'index'])->name('admin.members.index');
            Route::post('members', [MemberController::class, 'store'])->name('admin.members.store');
            Route::get('members/pending-verifications', [MemberController::class, 'pendingVerifications'])->name('admin.members.pending-verifications');
            Route::get('members/{member}', [MemberController::class, 'show'])->name('admin.members.show');
            Route::patch('members/{member}', [MemberController::class, 'update'])->name('admin.members.update');
            Route::delete('members/{member}/unverified', [MemberController::class, 'destroyUnverified'])->name('admin.members.destroy-unverified');
            Route::post('members/{member}/credentials', [MemberController::class, 'sendCredentials'])
                ->middleware('throttle:6,1')
                ->name('admin.members.credentials');
            Route::get('banks', [BankController::class, 'index'])->name('admin.banks.index');
            Route::get('members/{member}/transactions', [MemberController::class, 'transactions'])->name('admin.members.transactions');
            Route::post('members/{member}/approve', [MemberController::class, 'approve'])->name('admin.members.approve');
            Route::post('members/{member}/reject', [MemberController::class, 'reject'])->name('admin.members.reject');
            // suspend / reinstate work for both members and staff accounts
            Route::post('members/{member}/suspend', [MemberController::class, 'suspend'])->name('admin.members.suspend');
            Route::post('members/{member}/reinstate', [MemberController::class, 'reinstate'])->name('admin.members.reinstate');

            Route::prefix('staff')->group(function (): void {
                Route::get('/', [StaffController::class, 'index'])->name('admin.staff.index');
                Route::post('/', [StaffController::class, 'store'])->name('admin.staff.store');
                Route::patch('{staff}/role', [StaffController::class, 'assignRole'])->name('admin.staff.assign-role');
            });

            Route::prefix('notification-settings')->group(function (): void {
                Route::get('/', [NotificationSettingController::class, 'index'])->name('admin.notification-settings.index');
                Route::put('/', [NotificationSettingController::class, 'update'])->name('admin.notification-settings.update');
                // reminder-days MUST be declared before the {event} wildcard route
                Route::patch('reminder-days', [NotificationSettingController::class, 'updateReminderDays'])->name('admin.notification-settings.reminder-days');
                Route::patch('{event}', [NotificationSettingController::class, 'updateSingle'])->name('admin.notification-settings.update-single');
            });

            Route::prefix('announcements')->group(function (): void {
                Route::get('/', [AnnouncementController::class, 'index'])->name('admin.announcements.index');
                Route::post('/', [AnnouncementController::class, 'store'])->name('admin.announcements.store');
                Route::get('{announcement}', [AnnouncementController::class, 'show'])->name('admin.announcements.show');
                Route::delete('{announcement}', [AnnouncementController::class, 'destroy'])->name('admin.announcements.destroy');
            });

            Route::get('savings-cycles', [SavingsCycleController::class, 'index'])->name('admin.savings-cycles.index');
            Route::post('savings-cycles', [SavingsCycleController::class, 'upsert'])->name('admin.savings-cycles.upsert');
            Route::get('savings-cycles/{savingsCycle}', [SavingsCycleController::class, 'show'])->name('admin.savings-cycles.show');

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

            Route::prefix('payouts')->group(function (): void {
                Route::get('/', [InterestPayoutController::class, 'batches'])->name('admin.payouts.index');
                Route::get('items', [InterestPayoutController::class, 'allPayouts'])->name('admin.payouts.items');
            });

            Route::prefix('contact-submissions')->group(function (): void {
                Route::get('/', [ContactSubmissionController::class, 'index'])->name('admin.contact-submissions.index');
                Route::get('{contactSubmission}', [ContactSubmissionController::class, 'show'])->name('admin.contact-submissions.show');
            });

            Route::prefix('interest')->group(function (): void {
                Route::get('/', [InterestConfigController::class, 'index'])->name('admin.interest.index');
                Route::post('/', [InterestConfigController::class, 'store'])->name('admin.interest.store');
                Route::get('year/{year}', [InterestConfigController::class, 'year'])
                    ->where('year', '[0-9]{4}')
                    ->name('admin.interest.year');
                Route::get('{interestConfig}', [InterestConfigController::class, 'show'])->name('admin.interest.show');
                Route::patch('{interestConfig}', [InterestConfigController::class, 'update'])->name('admin.interest.update');
                Route::delete('{interestConfig}', [InterestConfigController::class, 'destroy'])->name('admin.interest.destroy');
                Route::post('{interestConfig}/calculate', [InterestConfigController::class, 'calculate'])->name('admin.interest.calculate');
                Route::post('{interestConfig}/submit', [InterestConfigController::class, 'submit'])->name('admin.interest.submit');
                Route::post('{interestConfig}/approve', [InterestConfigController::class, 'approve'])->name('admin.interest.approve');
                Route::post('{interestConfig}/reject', [InterestConfigController::class, 'reject'])->name('admin.interest.reject');
                Route::get('{interestConfig}/entries', [InterestConfigController::class, 'entries'])->name('admin.interest.entries');
                Route::get('{interestConfig}/entries/export', [InterestConfigController::class, 'exportEntries'])->name('admin.interest.entries.export');
                Route::post('{interestConfig}/entries/{entry}/exception', [InterestConfigController::class, 'grantException'])->name('admin.interest.entries.exception');
                Route::post('{interestConfig}/notify', [InterestConfigController::class, 'notifyMembers'])->name('admin.interest.notify');
                Route::get('{interestConfig}/payouts', [InterestPayoutController::class, 'index'])->name('admin.interest.payouts.index');
                Route::post('{interestConfig}/payouts', [InterestPayoutController::class, 'store'])->name('admin.interest.payouts.store');
                Route::post('{interestConfig}/payouts/disburse', [InterestPayoutController::class, 'disburse'])->name('admin.interest.payouts.disburse');
                Route::get('{interestConfig}/history', [InterestPayoutController::class, 'history'])->name('admin.interest.history');
            });
        });
});
