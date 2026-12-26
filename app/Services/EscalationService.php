<?php

namespace App\Services;

use App\Exceptions\TicketWorkflowException;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Support\LocksTickets;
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
    use LocksTickets;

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
            $ticket = $this->lockTicket($ticketId);
            if ($ticket->state === 'closed') {
                return [];
            }

            $sla = $this->sla->evaluate($ticket, $now);
            $created = [];

            foreach (SlaEngine::CLOCKS as $clock) {
                $clockResult = $sla[$clock];
                if (!$clockResult['breached']) {
                    continue;
                }
                $level = $this->nextLevel($this->latestEscalation($ticket->id, $clock), $clockResult, $now);
                if ($level === null) {
                    continue;
                }
                $created[] = $this->recordEscalation($ticket, $clock, $level, $clockResult, $now);
            }

            return $created;
        });
    }

    /** The role that received the escalation may acknowledge it, and so may an administrator. */
    public function canAcknowledge(User $user, TicketEscalation $escalation): bool
    {
        return Role::is($user, $escalation->to_role, Role::ADMINISTRATOR);
    }

    /** The authority that received the escalation (or an administrator) takes ownership of it. */
    public function acknowledge(TicketEscalation $escalation, User $actor, ?string $note = null): TicketEscalation
    {
        return DB::transaction(function () use ($escalation, $actor, $note) {
            $this->lockTicket($escalation->ticket_id);
            $locked = TicketEscalation::whereKey($escalation->id)->lockForUpdate()->firstOrFail();

            if (!$this->canAcknowledge($actor, $locked)) {
                $roles = implode(' or ', array_unique([$locked->to_role, Role::ADMINISTRATOR]));
                throw new TicketWorkflowException("Escalation #{$locked->id} can only be acknowledged by the {$roles} role.");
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

    // ---------------------------------------------------------------------

    /** The highest-level escalation already recorded for this ticket's clock, locked. */
    private function latestEscalation(int $ticketId, string $clock): ?TicketEscalation
    {
        return TicketEscalation::where('ticket_id', $ticketId)->where('clock', $clock)
            ->orderByDesc('level')->lockForUpdate()->first();
    }

    /**
     * Decompose Conditional. A first breach goes to level 1. After that, it climbs one
     * level only if the clock is still running, nobody acknowledged the last level, the
     * chain has a next level, and step_minutes have passed. Otherwise: no new escalation.
     */
    private function nextLevel(?TicketEscalation $last, array $clockResult, Carbon $now): ?int
    {
        if (!$last) {
            return 1;
        }

        $mayClimb = !$clockResult['stopped']
            && $last->acknowledged_at === null
            && $last->level < count(config('escalation.chain'))
            && $this->sla->elapsedMinutes($last->escalated_at, $now) >= (int) config('escalation.step_minutes');

        return $mayClimb ? $last->level + 1 : null;
    }

    private function recordEscalation(Ticket $ticket, string $clock, int $level, array $clockResult, Carbon $now): TicketEscalation
    {
        $escalation = TicketEscalation::create([
            'ticket_id' => $ticket->id,
            'clock' => $clock,
            'level' => $level,
            'to_role' => config('escalation.chain')[$level - 1],
            'elapsed_minutes' => $clockResult['elapsed_minutes'],
            'target_minutes' => $clockResult['target_minutes'],
            'escalated_at' => $now,
        ]);
        $this->audit->append('ticket.escalated', [
            'ticket_id' => $ticket->id,
            'clock' => $clock,
            'level' => $level,
            'to_role' => $escalation->to_role,
            'elapsed_minutes' => $clockResult['elapsed_minutes'],
            'target_minutes' => $clockResult['target_minutes'],
        ], null, $escalation);

        return $escalation;
    }
}
