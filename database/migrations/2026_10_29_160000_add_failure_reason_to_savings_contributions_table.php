<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_contributions', function (Blueprint $table): void {
            $table->string('failure_reason')->nullable()->after('confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('savings_contributions', function (Blueprint $table): void {
            $table->dropColumn('failure_reason');
        });
    }
};
