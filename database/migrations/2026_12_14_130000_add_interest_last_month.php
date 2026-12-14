<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_cycles', function (Blueprint $table): void {
            $table->unsignedTinyInteger('interest_last_month')->nullable()->after('interest_days_per_year');
        });

        // The part of a member's savings that earns interest and picks the rate tier
        Schema::table('interest_entries', function (Blueprint $table): void {
            $table->decimal('interest_contributions', 15, 2)->nullable()->after('total_contributions');
        });
    }

    public function down(): void
    {
        Schema::table('savings_cycles', function (Blueprint $table): void {
            $table->dropColumn('interest_last_month');
        });

        Schema::table('interest_entries', function (Blueprint $table): void {
            $table->dropColumn('interest_contributions');
        });
    }
};
