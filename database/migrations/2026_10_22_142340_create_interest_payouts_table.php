<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('interest_payouts')) {
            return;
        }

        Schema::create('interest_payouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('interest_config_id')->constrained('interest_configs')->cascadeOnDelete();
            $table->foreignUuid('interest_entry_id')->constrained('interest_entries')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('users')->cascadeOnDelete();

            $table->decimal('savings_amount', 15, 2);
            $table->decimal('interest_amount', 15, 2);
            $table->decimal('total_payout', 15, 2);

            // pending | paid | failed
            $table->string('status', 20)->default('pending');
            $table->text('failure_reason')->nullable();

            // proof when manually marked as paid
            $table->string('proof_reference')->nullable();
            $table->foreignUuid('marked_paid_by_id')->nullable()->constrained('users');
            $table->timestamp('paid_at')->nullable();

            // gateway
            $table->string('gateway_reference')->nullable();
            $table->string('payout_account_snapshot')->nullable(); // "GTBank •••• 1000"

            $table->timestamps();

            $table->index(['interest_config_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_payouts');
    }
};
