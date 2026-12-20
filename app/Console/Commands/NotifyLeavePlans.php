<?php

namespace App\Console\Commands;

use App\Services\Personnel\LeavePlanService;
use Illuminate\Console\Command;

class NotifyLeavePlans extends Command
{
    protected $signature = 'leaves:plan-notices';

    protected $description = 'Planning de congé : invitation à déposer la demande (J-1 mois) et relance (+2 jours)';

    public function handle(LeavePlanService $service): int
    {
        $stats = $service->runNotices();
        $this->info(sprintf('Invitations : %d, relances : %d', $stats['invited'], $stats['reminded']));

        return self::SUCCESS;
    }
}
