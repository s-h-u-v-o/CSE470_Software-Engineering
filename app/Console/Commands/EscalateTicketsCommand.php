<?php

namespace App\Console\Commands;

use App\Services\EscalationService;
use Illuminate\Console\Command;

/** F19: escalate breached SLA clocks. Scheduled every minute in routes/console.php. */
class EscalateTicketsCommand extends Command
{
    protected $signature = 'tickets:escalate';

    protected $description = 'Record escalations for breached ticket SLA clocks.';

    public function handle(EscalationService $escalations): int
    {
        $created = $escalations->sweep();
        foreach ($created as $e) {
            $this->line("Ticket #{$e->ticket_id}: {$e->clock} breach escalated to {$e->to_role} (level {$e->level}).");
        }
        $this->info(count($created) . ' escalation(s) recorded.');

        return self::SUCCESS;
    }
}
