<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Savings\SendPaymentDueRemindersAction;
use Illuminate\Console\Command;

class SendPaymentRemindersCommand extends Command
{
    protected $signature = 'savings:send-payment-reminders';

    protected $description = 'Send in-app payment due reminders for active savings months';

    public function handle(SendPaymentDueRemindersAction $action): int
    {
        $sent = $action->execute();

        $this->info(sprintf('Dispatched %d payment reminder notification(s).', $sent));

        return self::SUCCESS;
    }
}
