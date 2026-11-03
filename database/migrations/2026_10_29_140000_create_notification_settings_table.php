<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_settings')) {
            Schema::create('notification_settings', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('event', 50)->unique();
                $table->boolean('in_app')->default(true);
                $table->boolean('email')->default(true);
                $table->boolean('sms')->default(false);
                $table->boolean('whatsapp')->default(false);
                $table->foreignUuid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('key', 100)->unique();
                $table->json('value')->nullable();
                $table->foreignUuid('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
        Schema::dropIfExists('notification_settings');
    }
};
