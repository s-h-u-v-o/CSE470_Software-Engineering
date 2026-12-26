<?php

namespace App\Services;

use App\Exceptions\TicketWorkflowException;
use App\Models\PartsRequisition;
use App\Models\Ticket;
use App\Models\User;
use App\Support\LocksTickets;
use App\Support\Role;
use Illuminate\Support\Facades\DB;

/**
 * F20: spare-parts requisition linked to a ticket.
 *
 * - Requesting a part on an assigned ticket moves it to awaiting_parts.
 *   More parts can be added while it waits.
 * - Receiving (or cancelling) the last open requisition resumes work: the ticket
 *   returns to assigned, and any SLA pause ends (F18 rule).
 * - Work cannot be resumed by hand while a requisition is still open.
 *
 * Lock order (brief Section 14): ticket row, then requisition rows, then the audit head.
 */
class PartsRequisitionService
{
    use LocksTickets;

    public function __construct(private TicketService $tickets, private AuditChainService $audit)
    {
    }

    public function request(Ticket $ticket, User $actor, string $partName, int $quantity, string $reason, ?string $partNumber = null): PartsRequisition
    {
        Role::require($actor, 'request spare parts', Role::ENGINEER, Role::SUPERVISOR);
        $this->requireText($partName, 'A part name is required.');
        if ($quantity < 1) {
            throw new TicketWorkflowException('Quantity must be at least 1.');
        }
        $this->requireText($reason, 'A reason is required for a parts requisition.');

        return DB::transaction(function () use ($ticket, $actor, $partName, $quantity, $reason, $partNumber) {
            $locked = $this->lockTicket($ticket->id);
            $this->assertCanRequestParts($locked);
            $this->assertEngineerOwns($locked, $actor);

            $requisition = PartsRequisition::create([
                'ticket_id' => $locked->id,
                'part_name' => trim($partName),
                'part_number' => $this->cleanPartNumber($partNumber),
                'quantity' => $quantity,
                'reason' => trim($reason),
                'status' => 'requested',
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);

            if ($locked->state === 'assigned') {
                $this->tickets->awaitParts($locked, $actor, "Parts requisition #{$requisition->id}: {$quantity} x {$requisition->part_name}");
            }
            $this->audit->append('parts.requested', $this->payload($requisition), $actor, $requisition);

            return $requisition;
        });
    }

    public function receive(PartsRequisition $requisition, User $actor, ?string $note = null): PartsRequisition
    {
        Role::require($actor, 'record parts receipt', Role::STORE_KEEPER, Role::ENGINEER, Role::SUPERVISOR);

        return $this->close($requisition, $actor, 'received', $note, 'parts.received');
    }

    public function cancel(PartsRequisition $requisition, User $actor, string $reason): PartsRequisition
    {
        Role::require($actor, 'cancel a parts requisition', Role::ENGINEER, Role::SUPERVISOR);
        $this->requireText($reason, 'A reason is required to cancel a requisition.');

        return $this->close($requisition, $actor, 'cancelled', $reason, 'parts.cancelled');
    }

    private function close(PartsRequisition $requisition, User $actor, string $status, ?string $note, string $auditType): PartsRequisition
    {
        return DB::transaction(function () use ($requisition, $actor, $status, $note, $auditType) {
            $ticket = $this->lockTicket($requisition->ticket_id);
            $locked = PartsRequisition::whereKey($requisition->id)->lockForUpdate()->firstOrFail();

            if (!$locked->isOpen()) {
                throw new TicketWorkflowException("Parts requisition #{$locked->id} is already {$locked->status}.");
            }
            if ($status === 'cancelled') {
                $this->assertEngineerOwns($ticket, $actor);
            }

            $locked->update(['status' => $status, 'closed_at' => now(), 'closed_by' => $actor->id, 'close_note' => $note]);

            $resumed = $this->resumeWorkIfNoPartsOutstanding($ticket, $actor, $locked);
            $this->audit->append($auditType, $this->payload($locked) + ['note' => $note, 'ticket_resumed' => $resumed], $actor, $locked);

            $requisition->setRawAttributes($locked->getAttributes(), true);

            return $requisition;
        });
    }

    /**
     * Receipt resumes work: once the last open requisition on a waiting ticket is closed,
     * the ticket goes back to the engineer. Returns whether that happened.
     */
    private function resumeWorkIfNoPartsOutstanding(Ticket $ticket, User $actor, PartsRequisition $closed): bool
    {
        $stillOpen = PartsRequisition::where('ticket_id', $ticket->id)->where('status', 'requested')->lockForUpdate()->exists();
        if ($stillOpen || $ticket->state !== 'awaiting_parts') {
            return false;
        }
        $this->tickets->resumeAfterParts($ticket, $actor,
            "All parts in hand (requisition #{$closed->id} {$closed->status})");

        return true;
    }

    private function assertCanRequestParts(Ticket $locked): void
    {
        if (!in_array($locked->state, ['assigned', 'awaiting_parts'], true)) {
            throw new TicketWorkflowException(
                "Parts can only be requested for an assigned ticket; ticket #{$locked->id} is '{$locked->state}'."
            );
        }
    }

    /** A blank part number is stored as "no part number". */
    private function cleanPartNumber(?string $partNumber): ?string
    {
        return $partNumber !== null && trim($partNumber) !== '' ? trim($partNumber) : null;
    }

    private function requireText(string $value, string $message): void
    {
        if (trim($value) === '') {
            throw new TicketWorkflowException($message);
        }
    }

    private function assertEngineerOwns(Ticket $ticket, User $actor): void
    {
        if (Role::is($actor, Role::ENGINEER) && $ticket->assigned_to !== $actor->id) {
            throw new TicketWorkflowException("Only the assigned engineer or a supervisor can manage parts for ticket #{$ticket->id}.");
        }
    }

    private function payload(PartsRequisition $requisition): array
    {
        return [
            'requisition_id' => $requisition->id,
            'ticket_id' => $requisition->ticket_id,
            'part_name' => $requisition->part_name,
            'part_number' => $requisition->part_number,
            'quantity' => $requisition->quantity,
            'status' => $requisition->status,
        ];
    }
}
