<?php

namespace App\Services\Gaps;

use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Services\SlaEngine;
use Illuminate\Support\Carbon;

/**
 * G4: an SLA clock is breached but no escalation was recorded for it (depends on F19).
 * One finding per breached clock, so a ticket can raise two.
 */
class SlaBreachWithoutEscalationRule implements GapRule
{
    public function __construct(private SlaEngine $sla)
    {
    }

    public function code(): string
    {
        return 'G4';
    }

    public function title(): string
    {
        return 'SLA breached with no escalation';
    }

    public function evaluate(Carbon $now): array
    {
        $findings = [];
        $tickets = Ticket::query()->whereNotNull('severity')->orderBy('id')->get();

        foreach ($tickets as $ticket) {
            $sla = $this->sla->evaluate($ticket, $now);
            foreach (SlaEngine::CLOCKS as $clock) {
                if ($sla[$clock]['breached'] && !$this->hasEscalation($ticket, $clock)) {
                    $findings[] = $this->findingFor($ticket, $clock, $sla[$clock]);
                }
            }
        }

        return $findings;
    }

    private function hasEscalation(Ticket $ticket, string $clock): bool
    {
        return TicketEscalation::where('ticket_id', $ticket->id)->where('clock', $clock)->exists();
    }

    private function findingFor(Ticket $ticket, string $clock, array $clockResult): GapFindingData
    {
        return new GapFindingData(
            'G4', 'ticket', $ticket->id,
            "Ticket #{$ticket->id} on asset #{$ticket->asset_id}: {$clock} SLA breached "
                . "({$clockResult['elapsed_minutes']} of {$clockResult['target_minutes']} min, {$ticket->severity}) with no escalation recorded.",
            [
                'ticket_id' => $ticket->id, 'asset_id' => $ticket->asset_id, 'state' => $ticket->state,
                'severity' => $ticket->severity, 'clock' => $clock,
                'elapsed_minutes' => $clockResult['elapsed_minutes'], 'target_minutes' => $clockResult['target_minutes'],
            ],
            'Run the escalation sweep (php artisan tickets:escalate) and review why the breach was not escalated.',
            $clock,
        );
    }
}
