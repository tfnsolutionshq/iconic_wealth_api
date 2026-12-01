<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Wallet\ApplyTransferStatusAction;
use App\Enums\WithdrawalStatus;
use App\Models\WithdrawalRequest;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class ReconcileWithdrawalsCommand extends Command
{
    protected $signature = 'withdrawals:reconcile';

    protected $description = 'Check unfinished withdrawal transfers with Paystack, in case a webhook was missed';

    public function handle(ApplyTransferStatusAction $action): int
    {
        $checked = 0;
        $failed = 0;

        WithdrawalRequest::query()
            ->whereNotNull('transfer_reference')
            ->where(fn (Builder $q) => $q
                ->where('status', WithdrawalStatus::PROCESSING->value)
                ->orWhere('status', WithdrawalStatus::APPROVED->value))
            ->lazyById(100)
            ->each(function (WithdrawalRequest $withdrawal) use ($action, &$checked, &$failed): void {
                try {
                    $action->execute($withdrawal, 'reconcile');
                    $checked++;
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                }
            });

        $this->info("Checked {$checked} transfer(s); {$failed} could not be checked.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
