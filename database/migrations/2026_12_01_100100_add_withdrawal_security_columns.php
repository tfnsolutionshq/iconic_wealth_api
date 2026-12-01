<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('security_changed_at')->nullable();
        });

        Schema::table('payout_bank_accounts', function (Blueprint $table): void {
            // The administrator who set these details directly, if one did
            $table->foreignUuid('set_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payout_bank_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('set_by_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('security_changed_at');
        });
    }
};
