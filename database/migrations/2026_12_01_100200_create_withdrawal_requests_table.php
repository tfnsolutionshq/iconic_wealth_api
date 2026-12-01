<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withdrawal_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            // Money records are never removed along with a user
            $table->foreignUuid('member_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('wallet_transaction_id')->unique()->constrained('wallet_transactions')->restrictOnDelete();

            $table->decimal('amount', 15, 2);
            $table->string('status', 20)->index();
            $table->text('note')->nullable();

            // Set while the request is open: the database allows one open request per member
            $table->uuid('open_member_id')->nullable()->unique();
            $table->string('idempotency_key', 100)->nullable();

            // Where the money goes, copied from the member's saved account
            $table->string('bank_code', 20);
            $table->string('bank_name');
            $table->string('account_number', 20);
            $table->string('account_name');

            $table->foreignUuid('reviewed_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignUuid('released_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('failure_reason')->nullable();

            // One-time code confirming the release of this request by one person
            $table->string('release_code_hash')->nullable();
            $table->uuid('release_code_user_id')->nullable();
            $table->timestamp('release_code_sent_at')->nullable();
            $table->timestamp('release_code_expires_at')->nullable();
            $table->unsignedSmallInteger('release_code_attempts')->default(0);

            $table->string('transfer_reference', 50)->nullable()->unique();
            $table->string('transfer_code')->nullable();
            $table->string('recipient_code')->nullable();
            $table->string('gateway_status', 30)->nullable();
            $table->boolean('needs_attention')->default(false);
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamp('paid_at')->nullable();

            $table->timestamps();

            $table->unique(['member_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdrawal_requests');
    }
};
