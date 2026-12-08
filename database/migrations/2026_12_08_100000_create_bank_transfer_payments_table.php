<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bank_transfer_payments')) {
            return;
        }

        Schema::create('bank_transfer_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('savings_contribution_id')->unique()->constrained('savings_contributions')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('users')->cascadeOnDelete();

            // Unique across the whole platform and case-sensitive ("abc12" is not "ABC12")
            $table->string('narration_code', 5);
            $table->decimal('amount', 15, 2);
            $table->string('bank_name');
            $table->string('account_number', 20);
            $table->string('account_name');
            $table->string('status', 20)->default('pending');
            $table->timestamp('marked_paid_at')->nullable();
            $table->foreignUuid('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['member_id', 'status']);
        });

        // MySQL compares strings case-insensitively unless told otherwise
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE bank_transfer_payments MODIFY narration_code VARCHAR(5) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
        }

        Schema::table('bank_transfer_payments', function (Blueprint $table): void {
            $table->unique('narration_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transfer_payments');
    }
};
