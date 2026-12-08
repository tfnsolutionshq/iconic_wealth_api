<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\Permissions;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Permissions::all() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $rolePermissions = [
            Roles::MEMBER => [
                ...Permissions::selfService(),
                ...Permissions::memberSavings(),
                ...Permissions::memberPayoutAccount(),
                ...Permissions::memberWallet(),
                Permissions::SAVINGS_SETTINGS_VIEW,
            ],
            Roles::SUPER_ADMIN => Permissions::all(),
            Roles::ADMIN => [
                ...Permissions::memberManagement(),
                ...Permissions::staffAccountStatus(),
                ...Permissions::selfService(),
                ...Permissions::savingsSettings(),
                ...Permissions::payoutAccountManagement(),
                ...Permissions::savingsAndTransactionReporting(),
                Permissions::INTEREST_CONFIGURE,
                Permissions::INTEREST_DISBURSE,
                Permissions::STAFF_VIEW_ANY,
                Permissions::STAFF_CREATE,
                Permissions::STAFF_ASSIGN_ROLE,
                Permissions::WALLET_MANAGE_WITHDRAWALS,
                ...Permissions::bankTransferReview(),
                Permissions::BANK_TRANSFERS_CONFIGURE,
                Permissions::NOTIFICATION_SETTINGS_VIEW,
                Permissions::NOTIFICATION_SETTINGS_UPDATE,
                Permissions::NOTIFICATIONS_ANNOUNCE,
                Permissions::ANNOUNCEMENTS_VIEW_ANY,
                Permissions::ANNOUNCEMENTS_DELETE,
            ],
            Roles::FINANCE => [
                ...Permissions::memberReadOnly(),
                ...Permissions::selfService(),
                ...Permissions::savingsSettings(),
                ...Permissions::savingsAndTransactionReporting(),
                Permissions::INTEREST_CONFIGURE,
                Permissions::INTEREST_DISBURSE,
                Permissions::PAYOUT_ACCOUNT_VIEW_ANY,
                Permissions::WALLET_MANAGE_WITHDRAWALS,
                ...Permissions::bankTransferReview(),
            ],
            Roles::SUPPORT => [
                ...Permissions::memberReadOnly(),
                ...Permissions::selfService(),
                ...Permissions::savingsSettings(),
                Permissions::SAVINGS_VIEW_ANY,
                Permissions::PAYOUT_ACCOUNT_VIEW_ANY,
            ],
        ];

        foreach ($rolePermissions as $roleName => $permissions) {
            $role = Role::findOrCreate($roleName, 'web');
            $role->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
