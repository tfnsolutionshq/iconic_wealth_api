<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Added here rather than by re-running the seeder, which would overwrite roles
 * that administrators have since customised.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate('wallet:release-withdrawals', 'web');

        Role::query()->where('name', 'super-admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', 'wallet:release-withdrawals')->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
