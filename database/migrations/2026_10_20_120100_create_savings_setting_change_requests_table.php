<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('savings_setting_change_requests')) {
            return;
        }

        Schema::create('savings_setting_change_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('rule', 100)->index();
            $table->string('current_value')->nullable();
            $table->string('proposed_value');
            $table->text('reason');
            $table->string('status', 20)->index()->default('pending');
            $table->foreignUuid('requested_by_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->index(['rule', 'status'], 'savings_setting_requests_rule_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_setting_change_requests');
    }
};
