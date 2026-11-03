<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('interest_configs')) {
            return;
        }

        Schema::create('interest_configs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedSmallInteger('year')->unique();

            // Period setup
            $table->date('savings_start');
            $table->date('savings_end');
            $table->date('contribution_close');

            // Rule config
            $table->decimal('rate', 5, 2);                        // e.g. 5.00 = 5%
            $table->string('rounding', 10)->default('naira');     // naira | kobo
            $table->string('applies_to', 10)->default('all');     // all | selected
            // Proportional basis: a month with nothing saved forfeits interest
            $table->boolean('proportional_basis')->default(true);

            // Workflow
            $table->string('status', 20)->default('draft');
            // draft → submitted → approved | rejected → disbursing → completed

            $table->text('note')->nullable();                     // reviewer note on reject

            // Actors
            $table->foreignUuid('created_by_id')->constrained('users');
            $table->foreignUuid('submitted_by_id')->nullable()->constrained('users');
            $table->foreignUuid('reviewed_by_id')->nullable()->constrained('users');

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('calculation_run_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_configs');
    }
};
