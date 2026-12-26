<?php

namespace App\Services;

use App\Models\StatusEvent;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * F16 -> F10: a ticket that blocks readiness is unplanned downtime for its machine.
 *
 * Writes the same paired start/end status events the downtime ledger already
 * reads. TicketService calls sync() inside its transaction, while it holds the
 * ticket row lock, so one ticket can never have two open intervals.
 */
class TicketDowntimeRecorder
{
    public function __construct(private AuditChainService $audit)
    {
    }

    /** Open or close the ticket's downtime interval so that it matches $blocksReadiness. */
    public function sync(Ticket $lockedTicket, User $actor, bool $blocksReadiness): void
    {
        $open = $this->openInterval($lockedTicket);

        if ($blocksReadiness && !$open) {
            $this->append($lockedTicket, $actor, 'start', (string) Str::uuid(), "Ticket #{$lockedTicket->id} blocks use of this machine");
        } elseif (!$blocksReadiness && $open) {
            $this->append($lockedTicket, $actor, 'end', $open->cause_key, "Ticket #{$lockedTicket->id} no longer blocks use of this machine");
        }
    }

    private function openInterval(Ticket $ticket): ?StatusEvent
    {
        $endedKeys = StatusEvent::where('ticket_id', $ticket->id)->where('downtime_action', 'end')->pluck('cause_key');

        // Only 'unplanned' starts: a planned interval someone linked to this ticket by hand is not ours to close.
        return StatusEvent::where('ticket_id', $ticket->id)
            ->where('downtime_action', 'start')
            ->where('cause_type', 'unplanned')
            ->whereNotIn('cause_key', $endedKeys)
            ->orderBy('id')
            ->first();
    }

    private function append(Ticket $ticket, User $actor, string $action, string $causeKey, string $reason): void
    {
        $now = now();
        $event = StatusEvent::create([
            'asset_id' => $ticket->asset_id,
            'previous_state' => $action === 'start' ? null : 'downtime_started',
            'next_state' => $action === 'start' ? 'downtime_started' : 'downtime_ended',
            'occurred_at' => $now,
            'recorded_at' => $now,
            'cause_type' => 'unplanned',
            'downtime_action' => $action,
            'cause_key' => $causeKey,
            'ticket_id' => $ticket->id,
            'actor_id' => $actor->id,
            'reason' => $reason,
        ]);
        $this->audit->append($action === 'start' ? 'asset.downtime_started' : 'asset.downtime_ended', [
            'asset_id' => (int) $ticket->asset_id,
            'status_event_id' => (int) $event->id,
            'cause_type' => 'unplanned',
            'cause_key' => $causeKey,
            'ticket_id' => (int) $ticket->id,
            'reason' => $reason,
        ], $actor, $event);
    }
}
