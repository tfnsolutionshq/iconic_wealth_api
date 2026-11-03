<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $pivotRole = $columnNames['role_pivot_key'] ?? 'role_id';
        $pivotPermission = $columnNames['permission_pivot_key'] ?? 'permission_id';
        $modelKey = $columnNames['model_morph_key'];

        if (Schema::hasTable($tableNames['permissions'])) {
            return;
        }
        Schema::create($tableNames['permissions'], static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            $table->unique(['name', 'guard_name']);
        });

        Schema::create($tableNames['roles'], static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();

            $table->unique(['name', 'guard_name']);
        });

        Schema::create($tableNames['model_has_permissions'], static function (Blueprint $table) use ($tableNames, $pivotPermission, $modelKey): void {
            $table->foreignUuid($pivotPermission)
                ->constrained($tableNames['permissions'])
                ->cascadeOnDelete();

            $table->string('model_type');
            $table->uuid($modelKey);

            $table->index([$modelKey, 'model_type'], 'model_has_permissions_model_type_index');

            $table->primary(
                [$pivotPermission, $modelKey, 'model_type'],
                'model_has_permissions_permission_model_type_primary'
            );
        });

        Schema::create($tableNames['model_has_roles'], static function (Blueprint $table) use ($tableNames, $pivotRole, $modelKey): void {
            $table->foreignUuid($pivotRole)
                ->constrained($tableNames['roles'])
                ->cascadeOnDelete();

            $table->string('model_type');
            $table->uuid($modelKey);

            $table->index([$modelKey, 'model_type'], 'model_has_roles_model_type_index');

            $table->primary(
                [$pivotRole, $modelKey, 'model_type'],
                'model_has_roles_role_model_type_primary'
            );
        });

        Schema::create($tableNames['role_has_permissions'], static function (Blueprint $table) use ($tableNames, $pivotRole, $pivotPermission): void {
            $table->foreignUuid($pivotPermission)
                ->constrained($tableNames['permissions'])
                ->cascadeOnDelete();

            $table->foreignUuid($pivotRole)
                ->constrained($tableNames['roles'])
                ->cascadeOnDelete();

            $table->primary(
                [$pivotPermission, $pivotRole],
                'role_has_permissions_permission_role_primary'
            );
        });

        app('cache')
            ->store(config('permission.cache.store') !== 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        $tableNames = config('permission.table_names');

        Schema::dropIfExists($tableNames['role_has_permissions']);
        Schema::dropIfExists($tableNames['model_has_roles']);
        Schema::dropIfExists($tableNames['model_has_permissions']);
        Schema::dropIfExists($tableNames['roles']);
        Schema::dropIfExists($tableNames['permissions']);
    }
};
