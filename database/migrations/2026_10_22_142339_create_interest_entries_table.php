<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('interest_entries')) {
            return;
        }

        Schema::create('interest_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('interest_config_id')->constrained('interest_configs')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('users')->cascadeOnDelete();

            $table->decimal('total_contributions', 15, 2)->default(0);
            $table->decimal('share_percent', 8, 4)->default(0);   // e.g. 14.1000
            $table->decimal('interest_amount', 15, 2)->default(0);

            // eligible | forfeited | exception
            $table->string('status', 20)->default('eligible');
            // reason when forfeited (e.g. "August closed with nothing saved")
            $table->text('forfeiture_reason')->nullable();
            // super-admin can override a forfeiture
            $table->boolean('exception_granted')->default(false);
            $table->foreignUuid('exception_granted_by_id')->nullable()->constrained('users');

            $table->unique(['interest_config_id', 'member_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_entries');
    }
};
