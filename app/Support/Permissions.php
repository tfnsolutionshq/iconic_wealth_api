<?php

declare(strict_types=1);

namespace App\Support;

final class Permissions
{
    public const MEMBERS_VIEW_ANY = 'members:view-any';

    public const MEMBERS_VIEW = 'members:view';

    public const MEMBERS_CREATE = 'members:create';

    public const MEMBERS_APPROVE = 'members:approve';

    public const MEMBERS_REJECT = 'members:reject';

    public const MEMBERS_SUSPEND = 'members:suspend';

    public const MEMBERS_REINSTATE = 'members:reinstate';

    public const MEMBERS_UPDATE = 'members:update';

    public const MEMBERS_RESET_CREDENTIALS = 'members:reset-credentials';

    public const STAFF_SUSPEND = 'staff:suspend';

    public const STAFF_REINSTATE = 'staff:reinstate';

    public const STAFF_VIEW_ANY = 'staff:view-any';

    public const STAFF_CREATE = 'staff:create';

    public const STAFF_ASSIGN_ROLE = 'staff:assign-role';

    public const PROFILE_UPDATE = 'profile:update';

    public const PROFILE_CHANGE_PASSWORD = 'profile:change-password';

    public const SAVINGS_SETTINGS_VIEW = 'savings-settings:view';

    public const SAVINGS_SETTINGS_REQUEST_CHANGE = 'savings-settings:request-change';

    public const SAVINGS_SETTINGS_APPROVE = 'savings-settings:approve';

    public const SAVINGS_VIEW_OWN = 'savings:view-own';

    public const SAVINGS_SET_TARGET = 'savings:set-target';

    public const SAVINGS_LOCK_MONTH = 'savings:lock-month';

    public const SAVINGS_CONTRIBUTE = 'savings:contribute';

    public const PAYOUT_ACCOUNT_VIEW_OWN = 'payout-account:view-own';

    public const PAYOUT_ACCOUNT_SETUP = 'payout-account:setup';

    public const PAYOUT_ACCOUNT_REQUEST_CHANGE = 'payout-account:request-change';

    public const PAYOUT_ACCOUNT_VERIFY = 'payout-account:verify';

    public const PAYOUT_ACCOUNT_VIEW_ANY = 'payout-account:view-any';

    public const PAYOUT_ACCOUNT_APPROVE_CHANGE = 'payout-account:approve-change';

    public const PAYOUT_ACCOUNT_REJECT_CHANGE = 'payout-account:reject-change';

    public const WALLET_VIEW = 'wallet:view';

    public const WALLET_FUND = 'wallet:fund';

    public const WALLET_WITHDRAW = 'wallet:withdraw';

    public const WALLET_MANAGE_WITHDRAWALS = 'wallet:manage-withdrawals';

    /** Sending the money. Held by super administrators only. */
    public const WALLET_RELEASE_WITHDRAWALS = 'wallet:release-withdrawals';

    public const SAVINGS_VIEW_ANY = 'savings:view-any';

    public const TRANSACTIONS_VIEW_ANY = 'transactions:view-any';

    public const ROLES_MANAGE_PERMISSIONS = 'roles:manage-permissions';

    public const INTEREST_CONFIGURE = 'interest:configure';

    public const INTEREST_APPROVE = 'interest:approve';

    public const INTEREST_DISBURSE = 'interest:disburse';

    public const AUDIT_LOGS_VIEW_ANY = 'audit-logs:view-any';

    public const NOTIFICATION_SETTINGS_VIEW = 'notification-settings:view';

    public const NOTIFICATION_SETTINGS_UPDATE = 'notification-settings:update';

    public const NOTIFICATIONS_VIEW_OWN = 'notifications:view-own';

    public const NOTIFICATIONS_MANAGE_OWN = 'notifications:manage-own';

    public const NOTIFICATIONS_ANNOUNCE = 'notifications:announce';

    public const ANNOUNCEMENTS_VIEW_ANY = 'announcements:view-any';

    public const ANNOUNCEMENTS_DELETE = 'announcements:delete';

    public const TESTIMONIALS_VIEW_ANY = 'testimonials:view-any';

    public const TESTIMONIALS_CREATE = 'testimonials:create';

    public const TESTIMONIALS_UPDATE = 'testimonials:update';

    public const TESTIMONIALS_DELETE = 'testimonials:delete';

    public const TESTIMONIALS_PUBLISH = 'testimonials:publish';

    public const REPORTS_VIEW_ANY = 'reports:view-any';

    public const BANK_TRANSFERS_VIEW_ANY = 'bank-transfers:view-any';

    /** Approving or rejecting a member's manual bank transfer. */
    public const BANK_TRANSFERS_APPROVE = 'bank-transfers:approve';

    /** Changing the company bank account members transfer to. */
    public const BANK_TRANSFERS_CONFIGURE = 'bank-transfers:configure';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::MEMBERS_VIEW_ANY,
            self::MEMBERS_VIEW,
            self::MEMBERS_CREATE,
            self::MEMBERS_APPROVE,
            self::MEMBERS_REJECT,
            self::MEMBERS_SUSPEND,
            self::MEMBERS_REINSTATE,
            self::MEMBERS_UPDATE,
            self::MEMBERS_RESET_CREDENTIALS,
            self::STAFF_SUSPEND,
            self::STAFF_REINSTATE,
            self::STAFF_VIEW_ANY,
            self::STAFF_CREATE,
            self::STAFF_ASSIGN_ROLE,
            self::PROFILE_UPDATE,
            self::PROFILE_CHANGE_PASSWORD,
            self::SAVINGS_SETTINGS_VIEW,
            self::SAVINGS_SETTINGS_REQUEST_CHANGE,
            self::SAVINGS_SETTINGS_APPROVE,
            ...self::memberSavings(),
            ...self::memberPayoutAccount(),
            ...self::payoutAccountManagement(),
            ...self::memberWallet(),
            self::WALLET_MANAGE_WITHDRAWALS,
            self::WALLET_RELEASE_WITHDRAWALS,
            self::SAVINGS_VIEW_ANY,
            self::TRANSACTIONS_VIEW_ANY,
            self::ROLES_MANAGE_PERMISSIONS,
            self::INTEREST_CONFIGURE,
            self::INTEREST_APPROVE,
            self::INTEREST_DISBURSE,
            self::AUDIT_LOGS_VIEW_ANY,
            self::NOTIFICATION_SETTINGS_VIEW,
            self::NOTIFICATION_SETTINGS_UPDATE,
            self::NOTIFICATIONS_VIEW_OWN,
            self::NOTIFICATIONS_MANAGE_OWN,
            self::NOTIFICATIONS_ANNOUNCE,
            self::ANNOUNCEMENTS_VIEW_ANY,
            self::ANNOUNCEMENTS_DELETE,
            self::TESTIMONIALS_VIEW_ANY,
            self::TESTIMONIALS_CREATE,
            self::TESTIMONIALS_UPDATE,
            self::TESTIMONIALS_DELETE,
            self::TESTIMONIALS_PUBLISH,
            self::REPORTS_VIEW_ANY,
            self::BANK_TRANSFERS_VIEW_ANY,
            self::BANK_TRANSFERS_APPROVE,
            self::BANK_TRANSFERS_CONFIGURE,
        ];
    }

    /**
     * Reviewing and approving members' manual bank transfers.
     *
     * @return list<string>
     */
    public static function bankTransferReview(): array
    {
        return [
            self::BANK_TRANSFERS_VIEW_ANY,
            self::BANK_TRANSFERS_APPROVE,
        ];
    }

    /**
     * Permissions every authenticated account holds over its own record.
     *
     * @return list<string>
     */
    public static function selfService(): array
    {
        return [
            self::PROFILE_UPDATE,
            self::PROFILE_CHANGE_PASSWORD,
            self::NOTIFICATIONS_VIEW_OWN,
            self::NOTIFICATIONS_MANAGE_OWN,
        ];
    }

    /**
     * @return list<string>
     */
    public static function memberManagement(): array
    {
        return [
            self::MEMBERS_VIEW_ANY,
            self::MEMBERS_VIEW,
            self::MEMBERS_CREATE,
            self::MEMBERS_APPROVE,
            self::MEMBERS_REJECT,
            self::MEMBERS_SUSPEND,
            self::MEMBERS_REINSTATE,
            self::MEMBERS_UPDATE,
            self::MEMBERS_RESET_CREDENTIALS,
        ];
    }

    /**
     * Suspend / reinstate capabilities over platform (staff) accounts.
     *
     * @return list<string>
     */
    public static function staffAccountStatus(): array
    {
        return [
            self::STAFF_SUSPEND,
            self::STAFF_REINSTATE,
        ];
    }

    /**
     * @return list<string>
     */
    public static function memberReadOnly(): array
    {
        return [
            self::MEMBERS_VIEW_ANY,
            self::MEMBERS_VIEW,
        ];
    }

    /**
     * Savings capabilities a member holds over their own savings months.
     *
     * @return list<string>
     */
    public static function memberSavings(): array
    {
        return [
            self::SAVINGS_VIEW_OWN,
            self::SAVINGS_SET_TARGET,
            self::SAVINGS_LOCK_MONTH,
            self::SAVINGS_CONTRIBUTE,
        ];
    }

    /**
     * Savings settings capabilities held by every staff role.
     *
     * @return list<string>
     */
    public static function savingsSettings(): array
    {
        return [
            self::SAVINGS_SETTINGS_VIEW,
            self::SAVINGS_SETTINGS_REQUEST_CHANGE,
        ];
    }

    /**
     * Payout account capabilities a member holds over their own bank account.
     *
     * @return list<string>
     */
    public static function memberPayoutAccount(): array
    {
        return [
            self::PAYOUT_ACCOUNT_VIEW_OWN,
            self::PAYOUT_ACCOUNT_SETUP,
            self::PAYOUT_ACCOUNT_REQUEST_CHANGE,
            self::PAYOUT_ACCOUNT_VERIFY,
        ];
    }

    /**
     * Payout account management capabilities for administrators and finance.
     *
     * @return list<string>
     */
    public static function payoutAccountManagement(): array
    {
        return [
            self::PAYOUT_ACCOUNT_VIEW_ANY,
            self::PAYOUT_ACCOUNT_APPROVE_CHANGE,
            self::PAYOUT_ACCOUNT_REJECT_CHANGE,
        ];
    }

    public static function memberWallet(): array
    {
        return [
            self::WALLET_VIEW,
            self::WALLET_FUND,
            self::WALLET_WITHDRAW,
        ];
    }

    /**
     * @return list<string>
     */
    public static function savingsAndTransactionReporting(): array
    {
        return [
            self::SAVINGS_VIEW_ANY,
            self::TRANSACTIONS_VIEW_ANY,
            self::REPORTS_VIEW_ANY,
        ];
    }

    /**
     * @return list<string>
     */
    public static function interestManagement(): array
    {
        return [
            self::INTEREST_CONFIGURE,
            self::INTEREST_APPROVE,
            self::INTEREST_DISBURSE,
        ];
    }
}
