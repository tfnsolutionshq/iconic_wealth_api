<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payout_bank_account_change_requests')) {
            return;
        }

        Schema::create('payout_bank_account_change_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')
                ->constrained('users', indexName: 'payout_change_user_id_fk')
                ->cascadeOnDelete();

            $table->foreignUuid('payout_bank_account_id')
                ->nullable()
                ->constrained('payout_bank_accounts', indexName: 'payout_change_account_id_fk')
                ->nullOnDelete();

            $table->string('current_bank_name', 100)->nullable();
            $table->string('current_bank_code', 20)->nullable();
            $table->string('current_account_number', 20)->nullable();
            $table->string('current_account_name', 150)->nullable();

            $table->string('new_bank_name', 100);
            $table->string('new_bank_code', 20);
            $table->string('new_account_number', 20);
            $table->string('new_account_name', 150);
            $table->text('reason');

            $table->string('status', 20)->default('pending')->index();
            $table->foreignUuid('reviewed_by_id')
                ->nullable()
                ->constrained('users', indexName: 'payout_change_reviewer_id_fk')
                ->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'payout_change_req_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_bank_account_change_requests');
    }
};
