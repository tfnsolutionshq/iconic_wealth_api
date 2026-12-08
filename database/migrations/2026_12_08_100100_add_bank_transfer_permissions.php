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
    /**
     * @var array<string, list<string>> role => permissions
     */
    private const GRANTS = [
        'super-admin' => ['bank-transfers:view-any', 'bank-transfers:approve', 'bank-transfers:configure'],
        'admin' => ['bank-transfers:view-any', 'bank-transfers:approve', 'bank-transfers:configure'],
        'finance' => ['bank-transfers:view-any', 'bank-transfers:approve'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::GRANTS as $roleName => $permissions) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();

            foreach ($permissions as $name) {
                $permission = Permission::findOrCreate($name, 'web');
                $role?->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()
            ->whereIn('name', ['bank-transfers:view-any', 'bank-transfers:approve', 'bank-transfers:configure'])
            ->get()
            ->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
