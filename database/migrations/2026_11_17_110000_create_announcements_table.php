<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('created_by_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 64);
            $table->string('title');
            $table->text('message');
            $table->unsignedInteger('recipients_count')->default(0);
            $table->timestamps();

            $table->index(['type', 'created_at']);
        });

        Schema::table('in_app_notifications', function (Blueprint $table): void {
            $table->foreignUuid('announcement_id')
                ->nullable()
                ->after('user_id')
                ->constrained('announcements')
                ->cascadeOnDelete();

            $table->index('announcement_id');
        });
    }

    public function down(): void
    {
        Schema::table('in_app_notifications', function (Blueprint $table): void {
            $table->dropForeign(['announcement_id']);
            $table->dropIndex(['announcement_id']);
            $table->dropColumn('announcement_id');
        });

        Schema::dropIfExists('announcements');
    }
};
