<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('interest_payouts')
            ->select('interest_config_id', 'member_id')
            ->groupBy('interest_config_id', 'member_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            // Removing money records is a human decision, so stop here
            throw new RuntimeException(
                'Duplicate interest payouts exist for member id(s): '.$duplicates->pluck('member_id')->implode(', ')
                .'. Resolve them before migrating.'
            );
        }

        Schema::table('interest_payouts', function (Blueprint $table): void {
            $table->unique(['interest_config_id', 'member_id'], 'interest_payouts_config_member_unique');
        });
    }

    public function down(): void
    {
        Schema::table('interest_payouts', function (Blueprint $table): void {
            $table->dropUnique('interest_payouts_config_member_unique');
        });
    }
};
