<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('member_id', 6)->nullable()->unique();
            $table->string('user_type', 20)->default('member')->index();
            $table->string('status', 40)->default('pending_email_verification')->index();

            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->date('dob')->nullable();
            $table->string('gender', 20)->nullable();

            $table->string('email')->unique();
            $table->string('phone', 20)->unique();
            $table->timestamp('email_verified_at')->nullable();

            $table->string('state_of_residence', 100)->nullable();
            $table->text('residential_address')->nullable();
            $table->string('how_heard_about_us', 150)->nullable();

            $table->foreignUuid('referred_by_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('next_of_kin_name', 150)->nullable();
            $table->string('next_of_kin_relationship', 100)->nullable();
            $table->string('next_of_kin_phone', 20)->nullable();

            $table->string('password')->nullable();

            $table->foreignUuid('approved_by_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignUuid('rejected_by_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->foreignUuid('suspended_by_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('suspension_reason')->nullable();
            $table->timestamp('last_login_at')->nullable();

            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
