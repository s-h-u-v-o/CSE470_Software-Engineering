<?php

namespace App\Console\Commands;

use App\Exceptions\TicketWorkflowException;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;

/**
 * F17: claim a ticket from a separate process. The concurrency test starts
 * many of these at once, each with its own database connection.
 * Exit 0 = claimed, 1 = rejected. Prints one JSON line.
 */
class ClaimTicketCommand extends Command
{
    protected $signature = 'tickets:claim {ticket : Ticket id} {engineer : Engineer user id}
        {--start-at= : Unix time (float) to wait for, so racing processes start together}';

    protected $description = 'Claim a triaged ticket for an engineer (transactional, row-locked).';

    public function handle(TicketService $tickets): int
    {
        if ($startAt = (float) $this->option('start-at')) {
            while (($wait = $startAt - microtime(true)) > 0) {
                usleep((int) min($wait * 1_000_000, 50_000));
            }
        }

        try {
            $ticket = $tickets->claim(
                Ticket::findOrFail((int) $this->argument('ticket')),
                User::findOrFail((int) $this->argument('engineer')),
            );
            $this->line(json_encode(['claimed' => true, 'ticket_id' => $ticket->id, 'engineer_id' => $ticket->assigned_to]));

            return self::SUCCESS;
        } catch (TicketWorkflowException|AuthorizationException $e) {
            $this->line(json_encode(['claimed' => false, 'reason' => $e->getMessage()]));

            return self::FAILURE;
        }
    }
}
