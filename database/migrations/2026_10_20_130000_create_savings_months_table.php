<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('savings_months')) {
            return;
        }

        Schema::create('savings_months', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('member_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('period', 7);
            $table->decimal('target_amount', 15, 2)->nullable();
            $table->string('status', 20)->default('awaiting_target');
            $table->string('lock_type', 20)->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('target_set_at')->nullable();
            $table->timestamps();

            $table->unique(['member_id', 'period']);
            $table->index(['member_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_months');
    }
};
