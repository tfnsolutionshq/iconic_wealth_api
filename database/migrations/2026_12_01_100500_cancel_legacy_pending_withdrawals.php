<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pending withdrawals from the old flow were never debited and carry no bank
 * details, so they cannot enter the new one. No money moves; members resubmit.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('wallet_transactions')
            ->where('type', 'withdrawal')
            ->where('status', 'pending')
            ->whereNull('balance_after')
            ->update([
                'status' => 'failed',
                'note' => 'Cancelled during a system upgrade. Please submit your withdrawal again.',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Cancelled requests are not revived
    }
};
