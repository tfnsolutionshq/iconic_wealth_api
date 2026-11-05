<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('interest_config_members')) {
            return;
        }

        Schema::create('interest_config_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('interest_config_id')->constrained('interest_configs')->cascadeOnDelete();
            $table->foreignUuid('member_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['interest_config_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interest_config_members');
    }
};

