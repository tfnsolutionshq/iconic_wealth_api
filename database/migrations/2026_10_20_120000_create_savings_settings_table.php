<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('savings_settings')) {
            return;
        }

        Schema::create('savings_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('rule', 100)->unique();
            $table->string('value');
            $table->foreignUuid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_settings');
    }
};
