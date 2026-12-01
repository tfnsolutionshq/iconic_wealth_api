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
            // Each payment × months held, summed. Null on figures from the previous formula
            $table->decimal('amount_months', 18, 2)->nullable()->after('total_contributions');
        });
    }

    public function down(): void
    {
        Schema::table('interest_entries', function (Blueprint $table): void {
            $table->dropColumn('amount_months');
        });
    }
};
