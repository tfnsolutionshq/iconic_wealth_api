<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_cycles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedSmallInteger('year')->unique();
            $table->decimal('minimum_per_payment', 15, 2)->default(10000.00);
            $table->decimal('platform_charge_per_payment', 15, 2)->default(100.00);
            $table->string('mid_year_cutoff_month', 20)->default('September');
            $table->date('payout_date');
            $table->foreignUuid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignUuid('savings_cycle_id')
                ->nullable()
                ->after('approved_at')
                ->constrained('savings_cycles')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['savings_cycle_id']);
            $table->dropColumn('savings_cycle_id');
        });

        Schema::dropIfExists('savings_cycles');
    }
};
