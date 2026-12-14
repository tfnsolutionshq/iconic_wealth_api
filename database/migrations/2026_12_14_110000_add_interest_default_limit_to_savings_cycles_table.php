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
            $table->unsignedTinyInteger('interest_default_limit')->nullable()->after('lock_day');
        });
    }

    public function down(): void
    {
        Schema::table('savings_cycles', function (Blueprint $table): void {
            $table->dropColumn('interest_default_limit');
        });
    }
};
