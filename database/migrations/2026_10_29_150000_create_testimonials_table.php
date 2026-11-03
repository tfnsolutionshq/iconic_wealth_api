<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('testimonials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('descriptor')->nullable();
            $table->text('content');
            $table->boolean('agreed_to_appear')->default(false);
            $table->string('status', 20)->default('draft'); // draft | published
            $table->foreignUuid('created_by_id')->constrained('users');
            $table->foreignUuid('updated_by_id')->nullable()->constrained('users');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('testimonials');
    }
};
