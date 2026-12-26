<?php

namespace App\Support;

use App\Models\Ticket;

/**
 * One place for "lock this ticket row until the transaction ends".
 * Brief Section 14 lock order: ticket rows come before their related rows
 * (pauses, escalations, requisitions) and before the audit-chain head.
 */
trait LocksTickets
{
    protected function lockTicket(int $ticketId): Ticket
    {
        return Ticket::whereKey($ticketId)->lockForUpdate()->firstOrFail();
    }
}
