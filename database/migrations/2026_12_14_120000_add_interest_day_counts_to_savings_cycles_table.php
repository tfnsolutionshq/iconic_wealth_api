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
            $table->unsignedTinyInteger('interest_days_per_month')->nullable()->after('interest_default_limit');
            $table->unsignedSmallInteger('interest_days_per_year')->nullable()->after('interest_days_per_month');
        });
    }

    public function down(): void
    {
        Schema::table('savings_cycles', function (Blueprint $table): void {
            $table->dropColumn(['interest_days_per_month', 'interest_days_per_year']);
        });
    }
};
