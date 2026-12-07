<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            // The transfer fee the member pays on top of `amount`; fixed when the request is made.
            // Earlier requests carried no fee, so they default to zero.
            $table->decimal('fee', 15, 2)->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            $table->dropColumn('fee');
        });
    }
};
