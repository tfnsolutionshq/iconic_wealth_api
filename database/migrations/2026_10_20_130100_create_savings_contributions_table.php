<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('savings_contributions')) {
            return;
        }

        Schema::create('savings_contributions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('member_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('savings_month_id')->constrained('savings_months')->cascadeOnDelete();
            $table->string('reference')->unique();
            $table->decimal('amount', 15, 2);
            $table->decimal('platform_charge', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2);
            $table->string('channel', 30)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('gateway_reference')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['savings_month_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_contributions');
    }
};
