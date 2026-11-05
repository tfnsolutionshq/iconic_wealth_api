<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interest_configs', function (Blueprint $table): void {
            if (!Schema::hasColumn('interest_configs', 'rate_type')) {
                $table->string('rate_type', 10)->default('fixed')->after('contribution_close');
            }
            $table->decimal('rate', 5, 2)->nullable()->change();
        });

        if (!Schema::hasTable('interest_config_ranges')) {
            Schema::create('interest_config_ranges', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignUuid('interest_config_id')->constrained('interest_configs')->cascadeOnDelete();
                $table->decimal('from_amount', 15, 2);
                $table->decimal('to_amount', 15, 2)->nullable();
                $table->decimal('rate', 5, 2);
                $table->unsignedSmallInteger('order')->default(1);
                $table->timestamps();
            });
        }

        Schema::table('interest_entries', function (Blueprint $table): void {
            if (!Schema::hasColumn('interest_entries', 'applied_rate')) {
                $table->decimal('applied_rate', 5, 2)->nullable()->after('share_percent');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_config_ranges');

        Schema::table('interest_entries', function (Blueprint $table): void {
            if (Schema::hasColumn('interest_entries', 'applied_rate')) {
                $table->dropColumn('applied_rate');
            }
        });

        Schema::table('interest_configs', function (Blueprint $table): void {
            if (Schema::hasColumn('interest_configs', 'rate_type')) {
                $table->dropColumn('rate_type');
            }
        });
    }
};

