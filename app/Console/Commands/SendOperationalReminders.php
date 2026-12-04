<?php

namespace App\Console\Commands;

use App\Actions\Notifications\SendOperationalReminders as SendOperationalRemindersAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reservations:send-operational-reminders')]
#[Description('Send deduplicated pickup and return reminders and daily station operations digests')]
class SendOperationalReminders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SendOperationalRemindersAction $sendOperationalReminders): int
    {
        $sent = $sendOperationalReminders->handle(now());

        $this->info(sprintf('Notifications opérationnelles envoyées : %d', $sent));

        return self::SUCCESS;
    }
}
