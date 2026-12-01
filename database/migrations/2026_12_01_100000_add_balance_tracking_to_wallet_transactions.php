<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->decimal('balance_before', 15, 2)->nullable()->after('amount');
            $table->decimal('balance_after', 15, 2)->nullable()->after('balance_before');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->dropColumn(['balance_before', 'balance_after']);
        });
    }
};
