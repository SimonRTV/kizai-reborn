<?php

namespace App\Console\Commands;

use App\Actions\Maintenance\OpenDueMaintenance as OpenDueMaintenanceAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('maintenance:open-due')]
#[Description('Open the preventive maintenance work orders of every plan that has come due')]
class OpenDueMaintenance extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OpenDueMaintenanceAction $openDueMaintenance): int
    {
        $opened = $openDueMaintenance->handle(now());

        $this->info(sprintf('Entretiens préventifs ouverts : %d', $opened));

        return self::SUCCESS;
    }
}
