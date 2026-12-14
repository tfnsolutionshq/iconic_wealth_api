<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Savings\AutoLockSavingsMonthsAction;
use Illuminate\Console\Command;

class CloseSavingsMonthsCommand extends Command
{
    protected $signature = 'savings:close-months';

    protected $description = 'Close savings months whose deadline (the lock day of the following month) has passed';

    public function handle(AutoLockSavingsMonthsAction $action): int
    {
        $result = $action->execute();

        $this->info(sprintf(
            'Closed %d savings month(s): %d locked, %d defaulted.',
            $result['locked'] + $result['defaulted'],
            $result['locked'],
            $result['defaulted'],
        ));

        return self::SUCCESS;
    }
}
