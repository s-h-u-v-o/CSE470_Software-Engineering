<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use App\Support\Role;

/**
 * F16/F18: which actions to offer a person on the ticket page.
 *
 * This keeps the rules out of the Blade view. It only decides what to show:
 * TicketService and SlaEngine check every action again when it is submitted.
 */
class TicketActions
{
    /**
     * @param  array  $sla  the result of SlaEngine::evaluate() for this ticket
     * @return list<string> action names, for example ['repaired', 'await_parts', 'await_vendor']
     */
    public function availableTo(User $user, Ticket $ticket, array $sla): array
    {
        return [
            ...$this->workflowActions($user, $ticket),
            ...$this->supervisorExtras($user, $ticket, $sla),
        ];
    }

    /** The next steps in the ticket workflow. */
    private function workflowActions(User $user, Ticket $ticket): array
    {
        $isSupervisor = Role::is($user, Role::SUPERVISOR);
        $isEngineer = Role::is($user, Role::ENGINEER);
        $worksOnIt = $isSupervisor || ($isEngineer && $ticket->assigned_to === $user->id);

        return match ($ticket->state) {
            'reported' => $isSupervisor || $isEngineer ? ['triage'] : [],
            'triaged' => $isSupervisor ? ['assign'] : ($isEngineer ? ['claim'] : []),
            'assigned' => $worksOnIt ? ['repaired', 'await_parts', 'await_vendor'] : [],
            'awaiting_parts', 'awaiting_vendor' => $worksOnIt ? ['resume_work'] : [],
            'repaired' => $isSupervisor ? $this->verificationActions($user, $ticket) : [],
            'verified' => $isSupervisor ? ['close'] : [],
            default => [],
        };
    }

    private function verificationActions(User $supervisor, Ticket $ticket): array
    {
        $closeouts = $ticket->relationLoaded('repairCloseouts')
            ? $ticket->repairCloseouts
            : $ticket->repairCloseouts()->get();
        $repairerId = $closeouts->last()?->repairer_id;

        return $repairerId !== null && (int) $repairerId !== (int) $supervisor->id
            ? ['verify_pass', 'verify_fail']
            : [];
    }

    /** Things only a supervisor may do besides the next step: the SLA pause and a severity change. */
    private function supervisorExtras(User $user, Ticket $ticket, array $sla): array
    {
        if (!Role::is($user, Role::SUPERVISOR)) {
            return [];
        }

        $actions = [];
        if (in_array($ticket->state, TicketService::WAITING_STATES, true)) {
            if ($sla['paused']) {
                $actions[] = 'resume_sla';
            } elseif ($sla['policy']?->pause_allowed) {
                $actions[] = 'pause_sla';
            }
        }
        if (!in_array($ticket->state, ['reported', 'closed'], true)) {
            $actions[] = 'reclassify';
        }

        return $actions;
    }
}
