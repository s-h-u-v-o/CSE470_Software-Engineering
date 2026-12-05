<?php

namespace App\Services;

use App\Exceptions\TicketWorkflowException;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Support\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * F19: escalation chain for SLA breaches.
 *
 * - When a ticket's response or resolution clock is breached, the sweep records a
 *   level-1 escalation to the first role in config('escalation.chain').
 * - If that escalation is still unacknowledged after step_minutes and the clock is
 *   still running, it moves to the next level. It stops at the end of the chain.
 * - A clock that has already stopped (late assignment, late verification) still gets
 *   its level-1 record, so the breach is accounted for, but it does not climb.
 * - Every escalation and acknowledgement is written to the audit chain.
 *
 * Lock order (brief Section 14): ticket row, then escalation rows, then audit head.
 */
class EscalationService
{
    public function __construct(private SlaEngine $sla, private AuditChainService $audit)
    {
    }

    /** @return list<TicketEscalation> escalations created by this sweep */
    public function sweep(?Carbon $now = null): array
    {
        $now ??= now();
        $created = [];
        $ids = Ticket::query()->whereNotNull('severity')->where('state', '!=', 'closed')->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            array_push($created, ...$this->escalateTicket($id, $now));
        }

        return $created;
    }

    /** @return list<TicketEscalation> */
    public function escalateTicket(int $ticketId, ?Carbon $now = null): array
    {
        $now ??= now();

        return DB::transaction(function () use ($ticketId, $now) {
            $ticket = Ticket::whereKey($ticketId)->lockForUpdate()->firstOrFail();
            if ($ticket->state === 'closed') {
                return [];
            }

            $chain = config('escalation.chain');
            $step = (int) config('escalation.step_minutes');
            $sla = $this->sla->evaluate($ticket, $now);
            $created = [];

            foreach (['response', 'resolution'] as $clock) {
                $c = $sla[$clock];
                if (!$c['breached']) {
                    continue;
                }
                $last = TicketEscalation::where('ticket_id', $ticket->id)->where('clock', $clock)
                    ->orderByDesc('level')->lockForUpdate()->first();

                if (!$last) {
                    $level = 1;
                } elseif (!$c['stopped'] && $last->acknowledged_at === null && $last->level < count($chain)
                    && $last->escalated_at->diffInMinutes($now, true) >= $step) {
                    $level = $last->level + 1;
                } else {
                    continue;
                }

                $escalation = TicketEscalation::create([
                    'ticket_id' => $ticket->id,
                    'clock' => $clock,
                    'level' => $level,
                    'to_role' => $chain[$level - 1],
                    'elapsed_minutes' => $c['elapsed_minutes'],
                    'target_minutes' => $c['target_minutes'],
                    'escalated_at' => $now,
                ]);
                $this->audit->append('ticket.escalated', [
                    'ticket_id' => $ticket->id,
                    'clock' => $clock,
                    'level' => $level,
                    'to_role' => $escalation->to_role,
                    'elapsed_minutes' => $c['elapsed_minutes'],
                    'target_minutes' => $c['target_minutes'],
                ], null, $escalation);
                $created[] = $escalation;
            }

            return $created;
        });
    }

    /** The authority that received the escalation (or an administrator) takes ownership of it. */
    public function acknowledge(TicketEscalation $escalation, User $actor, ?string $note = null): TicketEscalation
    {
        return DB::transaction(function () use ($escalation, $actor, $note) {
            Ticket::whereKey($escalation->ticket_id)->lockForUpdate()->firstOrFail();
            $locked = TicketEscalation::whereKey($escalation->id)->lockForUpdate()->firstOrFail();

            if (!Role::is($actor, $locked->to_role, Role::ADMINISTRATOR)) {
                throw new TicketWorkflowException(
                    "Only a {$locked->to_role} or an administrator can acknowledge escalation #{$locked->id}."
                );
            }
            if ($locked->acknowledged_at !== null) {
                throw new TicketWorkflowException("Escalation #{$locked->id} was already acknowledged.");
            }

            $locked->update([
                'acknowledged_at' => now(),
                'acknowledged_by' => $actor->id,
                'acknowledgement_note' => $note,
            ]);
            $this->audit->append('ticket.escalation_acknowledged', [
                'escalation_id' => $locked->id,
                'ticket_id' => $locked->ticket_id,
                'clock' => $locked->clock,
                'level' => $locked->level,
                'note' => $note,
            ], $actor, $locked);

            $escalation->setRawAttributes($locked->getAttributes(), true);

            return $escalation;
        });
    }
}
