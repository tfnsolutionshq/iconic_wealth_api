<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interest_entries', function (Blueprint $table): void {
            if (! Schema::hasColumn('interest_entries', 'forfeiture_type')) {
                $table->string('forfeiture_type', 16)->nullable()->after('status');
            }
        });

        Schema::table('interest_configs', function (Blueprint $table): void {
            if (! Schema::hasColumn('interest_configs', 'members_notified_at')) {
                $table->timestamp('members_notified_at')->nullable()->after('calculation_run_at');
            }

            // Widen rounding column to accommodate nearest_naira / round_down_naira alongside naira / kobo
            $table->string('rounding', 24)->default('naira')->change();
        });
    }

    public function down(): void
    {
        Schema::table('interest_entries', function (Blueprint $table): void {
            if (Schema::hasColumn('interest_entries', 'forfeiture_type')) {
                $table->dropColumn('forfeiture_type');
            }
        });

        Schema::table('interest_configs', function (Blueprint $table): void {
            if (Schema::hasColumn('interest_configs', 'members_notified_at')) {
                $table->dropColumn('members_notified_at');
            }
        });
    }
};
