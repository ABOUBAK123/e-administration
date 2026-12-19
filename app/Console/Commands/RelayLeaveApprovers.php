<?php

namespace App\Console\Commands;

use App\Services\Personnel\LeaveApproverRelayService;
use Illuminate\Console\Command;

class RelayLeaveApprovers extends Command
{
    protected $signature = 'leaves:relay-approvers';

    protected $description = 'Congés : relais automatique vers l\'intérimaire d\'un valideur absent et rappel des valideurs en retard';

    public function handle(LeaveApproverRelayService $service): int
    {
        $stats = $service->run();
        $this->info(sprintf('Demandes examinées : %d, relayées : %d, rappels : %d', $stats['checked'], $stats['relayed'], $stats['reminded']));

        return self::SUCCESS;
    }
}
