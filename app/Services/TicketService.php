<?php

namespace App\Services;

use App\Exceptions\TicketClaimRejected;
use App\Exceptions\TicketWorkflowException;
use App\Models\Asset;
use App\Models\PartsRequisition;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketRepairCloseout;
use App\Models\User;
use App\Support\LocksTickets;
use App\Support\RetriesLockConflicts;
use App\Support\Role;
use App\Support\SeverityChange;
use Illuminate\Support\Facades\DB;

/**
 * F16/F22: guarded ticket workflow, repair closeout, and independent verification.
 *
 * reported -> triaged -> assigned -> (awaiting_parts | awaiting_vendor) -> repaired -> verified -> closed
 *
 * Every change runs in a transaction, locks the ticket row, re-checks the
 * current state, and appends a TicketEvent. Closed tickets are immutable.
 */
class TicketService
{
    use LocksTickets;
    use RetriesLockConflicts;

    public const SEVERITIES = ['critical', 'major', 'minor'];

    public const WAITING_STATES = ['awaiting_parts', 'awaiting_vendor'];

    /** States in which a ticket can block technical readiness (same set as ReadinessService). */
    public const BLOCKING_STATES = [
        'reported', 'triaged', 'assigned', 'awaiting_parts', 'awaiting_vendor', 'repaired',
    ];

    public const TRANSITIONS = [
        'reported' => ['triaged'],
        'triaged' => ['assigned'],
        'assigned' => ['awaiting_parts', 'awaiting_vendor', 'repaired'],
        'awaiting_parts' => ['assigned'],
        'awaiting_vendor' => ['assigned'],
        'repaired' => ['verified', 'assigned'], // failed verification returns to assigned
        'verified' => ['closed'],
        'closed' => [],
    ];

    public function __construct(
        private SlaEngine $sla,
        private AuditChainService $audit,
        private TicketDowntimeRecorder $downtime,
    ) {
    }

    /**
     * F17: transactional ticket claim (brief Section 14).
     *
     * 1. begin transaction  2. lock the ticket row  3. re-check it is triaged and unassigned
     * 4. set assignee and append the ticket event  5. append the audit entry (chain head locked last)
     * 6. commit. Concurrent claimers wait on the row lock, then see the ticket is taken and are rejected.
     *
     * @throws TicketClaimRejected when someone else already holds the ticket or it is not claimable
     */
    public function claim(Ticket $ticket, User $engineer): Ticket
    {
        Role::require($engineer, 'claim tickets', Role::ENGINEER);

        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($ticket, $engineer) {
            $locked = $this->lockTicket($ticket->id);
            $this->assertClaimable($locked, $engineer);

            $locked->assigned_to = $engineer->id;
            $locked->state = 'assigned';
            $locked->save();
            TicketEvent::record($locked, $engineer, 'claimed', 'triaged', 'assigned', 'Claimed by engineer');
            $this->downtime->sync($locked, $engineer, $this->blocksReadiness($locked));
            $this->audit->append('ticket.claimed', [
                'ticket_id' => $locked->id,
                'asset_id' => $locked->asset_id,
                'engineer_id' => $engineer->id,
                'from_state' => 'triaged',
                'to_state' => 'assigned',
            ], $engineer, $locked);

            return $this->sync($ticket, $locked);
        }));
    }

    /**
     * Report a fault. The reporter may flag a provisional severity so that a
     * critical fault blocks readiness immediately, before triage.
     */
    public function report(Asset $asset, User $reporter, string $description, ?string $provisionalSeverity = null): Ticket
    {
        Role::require($reporter, 'report a fault', ...array_diff(Role::ALL, [Role::AUDITOR]));
        $this->assertSeverity($provisionalSeverity, nullable: true);
        $this->requireText($description, 'A fault description is required.');
        if ($asset->lifecycle_state === 'retired') {
            throw new TicketWorkflowException('Cannot report a fault on a retired asset.');
        }

        return DB::transaction(function () use ($asset, $reporter, $description, $provisionalSeverity) {
            $now = now();
            $ticket = Ticket::create([
                'asset_id' => $asset->id,
                'reported_by' => $reporter->id,
                'state' => 'reported',
                'severity' => $provisionalSeverity,
                'description' => $description,
                'occurred_at' => $now,
                'recorded_at' => $now,
            ]);
            TicketEvent::record($ticket, $reporter, 'reported', null, 'reported', 'Fault reported', new SeverityChange(null, $provisionalSeverity));
            $this->downtime->sync($ticket, $reporter, $this->blocksReadiness($ticket));
            $this->audit->append('ticket.reported', [
                'ticket_id' => $ticket->id,
                'asset_id' => $ticket->asset_id,
                'severity' => $ticket->severity,
            ], $reporter, $ticket);

            return $ticket;
        });
    }

    /** Triage sets (or confirms) the severity. */
    public function triage(Ticket $ticket, User $actor, string $severity, ?string $note = null): Ticket
    {
        Role::require($actor, 'triage tickets', Role::ENGINEER, Role::SUPERVISOR);
        $this->assertSeverity($severity);

        return $this->move($ticket, $actor, 'triaged', 'triaged', $note, function (Ticket $locked) use ($severity) {
            $change = new SeverityChange($locked->severity, $severity);
            $locked->severity = $severity;

            return $change;
        });
    }

    /** Assign a biomedical engineer. An engineer assigning themselves is a claim. */
    public function assign(Ticket $ticket, User $actor, User $engineer, ?string $note = null): Ticket
    {
        Role::require($actor, 'assign tickets', Role::ENGINEER, Role::SUPERVISOR);
        if (!Role::is($engineer, Role::ENGINEER)) {
            throw new TicketWorkflowException("User #{$engineer->id} is not a biomedical engineer and cannot be assigned.");
        }
        if (Role::is($actor, Role::ENGINEER) && $actor->id !== $engineer->id) {
            throw new TicketWorkflowException('Engineers may only assign tickets to themselves; a supervisor assigns others.');
        }

        return $this->move($ticket, $actor, 'assigned', 'assigned', $note, function (Ticket $locked) use ($engineer) {
            if ($locked->assigned_to !== null) {
                throw new TicketWorkflowException("Ticket #{$locked->id} is already assigned.");
            }
            $locked->assigned_to = $engineer->id;
        });
    }

    public function awaitParts(Ticket $ticket, User $actor, string $reason): Ticket
    {
        return $this->workStep($ticket, $actor, 'awaiting_parts', 'awaiting_parts', $reason);
    }

    public function awaitVendor(Ticket $ticket, User $actor, string $reason): Ticket
    {
        return $this->workStep($ticket, $actor, 'awaiting_vendor', 'awaiting_vendor', $reason);
    }

    /** Parts/vendor arrived: back to assigned. Any active SLA pause ends here. */
    public function resumeWork(Ticket $ticket, User $actor, ?string $reason = null): Ticket
    {
        return $this->workStep($ticket, $actor, 'assigned', 'work_resumed', $reason, self::WAITING_STATES,
            fn (Ticket $locked) => $this->assertNoOpenRequisitions($locked));
    }

    /**
     * F20: parts arrived. Called by PartsRequisitionService once every open
     * requisition is received or cancelled, so the store keeper can restart work.
     */
    public function resumeAfterParts(Ticket $ticket, User $actor, string $reason): Ticket
    {
        Role::require($actor, 'record parts receipt', Role::STORE_KEEPER, Role::ENGINEER, Role::SUPERVISOR);

        return $this->move($ticket, $actor, 'assigned', 'parts_received', $reason,
            fn (Ticket $locked) => $this->assertNoOpenRequisitions($locked), ['awaiting_parts']);
    }

    public function markRepaired(Ticket $ticket, User $actor, array $checklist, ?string $note = null): Ticket
    {
        Role::require($actor, 'update repair work', Role::ENGINEER, Role::SUPERVISOR);
        $checklist = $this->validateRepairChecklist($checklist);

        return $this->workStep(
            $ticket,
            $actor,
            'repaired',
            'repaired',
            $note,
            ['assigned'],
            function (Ticket $locked) use ($actor, $checklist, $note) {
                $closeout = $locked->repairCloseouts()->create([
                    'repairer_id' => $actor->id,
                    'checklist' => $checklist,
                    'notes' => $note,
                    'submitted_at' => now(),
                ]);
                $this->audit->append('ticket.repair_closeout_submitted', [
                    'ticket_id' => $locked->id,
                    'repair_closeout_id' => $closeout->id,
                    'checklist' => $checklist,
                    'notes' => $note,
                ], $actor, $locked);
            }
        );
    }

    /** A different supervisor verifies the latest repair closeout; failure returns the ticket to assigned. */
    public function verify(Ticket $ticket, User $actor, bool $passed, ?string $note = null): Ticket
    {
        Role::require($actor, 'verify repairs', Role::SUPERVISOR);
        if (!$passed) {
            $this->requireText($note, 'A reason is required when verification fails.');
        }

        $requireIndependentRepairer = function (Ticket $locked) use ($actor): void {
            $closeout = $locked->repairCloseouts()->latest('id')->first();
            if ($closeout === null) {
                throw new TicketWorkflowException("Ticket #{$locked->id} cannot be verified without a repair closeout checklist.");
            }
            if ((int) $closeout->repairer_id === (int) $actor->id) {
                throw new TicketWorkflowException('The repairer cannot verify their own repair.');
            }
        };

        return $passed
            ? $this->move($ticket, $actor, 'verified', 'verified', $note, $requireIndependentRepairer, ['repaired'])
            : $this->move($ticket, $actor, 'assigned', 'verification_failed', $note, $requireIndependentRepairer, ['repaired']);
    }

    public function close(Ticket $ticket, User $actor, ?string $note = null): Ticket
    {
        Role::require($actor, 'close tickets', Role::SUPERVISOR);

        return $this->move($ticket, $actor, 'closed', 'closed', $note);
    }

    /** Supervisor-only severity change after triage. Old/new value, actor, reason and time are recorded. */
    public function reclassify(Ticket $ticket, User $actor, string $newSeverity, string $reason): Ticket
    {
        Role::require($actor, 'reclassify severity', Role::SUPERVISOR);
        $this->assertSeverity($newSeverity);
        $this->requireText($reason, 'A reason is required to reclassify severity.');

        return DB::transaction(function () use ($ticket, $actor, $newSeverity, $reason) {
            $locked = $this->lockTicket($ticket->id);
            $this->assertReclassifiable($locked, $newSeverity);

            $from = $locked->severity;
            $locked->severity = $newSeverity;
            $locked->save();
            TicketEvent::record($locked, $actor, 'severity_reclassified', $locked->state, $locked->state, $reason, new SeverityChange($from, $newSeverity));
            $this->downtime->sync($locked, $actor, $this->blocksReadiness($locked));
            $this->audit->append('ticket.severity_reclassified', [
                'ticket_id' => $locked->id,
                'asset_id' => $locked->asset_id,
                'state' => $locked->state,
                'from_severity' => $from,
                'to_severity' => $newSeverity,
                'reason' => $reason,
            ], $actor, $locked);

            return $this->sync($ticket, $locked);
        });
    }

    /** Whether this ticket blocks technical readiness under the facility's configured rules. */
    public function blocksReadiness(Ticket $ticket): bool
    {
        if (!in_array($ticket->state, self::BLOCKING_STATES, true)) {
            return false;
        }

        return match ($ticket->severity) {
            'critical' => true,
            'major' => (bool) config('readiness.major_blocks', false),
            default => false,
        };
    }

    public function allowedNextStates(Ticket $ticket): array
    {
        return self::TRANSITIONS[$ticket->state] ?? [];
    }

    // ---------------------------------------------------------------------

    /** Steps performed by the assigned engineer (or a supervisor). */
    private function workStep(Ticket $ticket, User $actor, string $to, string $eventType, ?string $reason, ?array $requireFrom = null, ?callable $guard = null): Ticket
    {
        Role::require($actor, 'update repair work', Role::ENGINEER, Role::SUPERVISOR);
        if ($this->isWaitingState($to)) {
            $this->requireText($reason, 'A reason is required when waiting for parts or a vendor.');
        }

        return $this->move($ticket, $actor, $to, $eventType, $reason, function (Ticket $locked) use ($actor, $guard) {
            if (Role::is($actor, Role::ENGINEER) && $locked->assigned_to !== $actor->id) {
                throw new TicketWorkflowException("Only the assigned engineer or a supervisor can update ticket #{$locked->id}.");
            }
            if ($guard) {
                $guard($locked);
            }
        }, $requireFrom);
    }

    /**
     * Guarded state change. $mutate may adjust the locked ticket and may
     * return a SeverityChange to record on the event.
     * $requireFrom narrows the allowed source states for this specific action.
     */
    private function move(Ticket $ticket, User $actor, string $to, string $eventType, ?string $reason, ?callable $mutate = null, ?array $requireFrom = null): Ticket
    {
        return DB::transaction(function () use ($ticket, $actor, $to, $eventType, $reason, $mutate, $requireFrom) {
            $locked = $this->lockTicket($ticket->id);
            $from = $locked->state;
            $this->assertTransitionAllowed($locked, $to, $eventType, $requireFrom);

            $severityChange = $mutate ? $mutate($locked) : null;
            $locked->state = $to;
            $locked->save();

            TicketEvent::record($locked, $actor, $eventType, $from, $to, $reason, $severityChange);

            $this->endPauseIfLeavingWaitingState($locked, $actor, $from, $to);
            $this->downtime->sync($locked, $actor, $this->blocksReadiness($locked));
            $this->audit->append('ticket.'.$eventType, [
                'ticket_id' => $locked->id,
                'asset_id' => $locked->asset_id,
                'from_state' => $from,
                'to_state' => $to,
                'severity' => $locked->severity,
                'assigned_to' => $locked->assigned_to,
                'reason' => $reason,
            ], $actor, $locked);

            return $this->sync($ticket, $locked);
        });
    }

    /** F17: only a triaged ticket that nobody holds can be claimed. */
    private function assertClaimable(Ticket $locked, User $engineer): void
    {
        if ($locked->assigned_to !== null) {
            throw new TicketClaimRejected($locked->assigned_to === $engineer->id
                ? "You have already claimed ticket #{$locked->id}."
                : "Ticket #{$locked->id} was already claimed by user #{$locked->assigned_to}.");
        }
        if ($locked->state !== 'triaged') {
            throw new TicketClaimRejected(
                "Ticket #{$locked->id} is '{$locked->state}'; only triaged, unassigned tickets can be claimed."
            );
        }
    }

    /** Severity can change only after triage, before closure, and to a different value. */
    private function assertReclassifiable(Ticket $locked, string $newSeverity): void
    {
        if ($locked->state === 'closed') {
            throw new TicketWorkflowException("Ticket #{$locked->id} is closed and immutable.");
        }
        if ($locked->state === 'reported') {
            throw new TicketWorkflowException("Ticket #{$locked->id} has not been triaged; set severity through triage.");
        }
        if ($locked->severity === $newSeverity) {
            throw new TicketWorkflowException("Ticket #{$locked->id} is already {$newSeverity}.");
        }
    }

    /** The state machine (TRANSITIONS) plus any narrower source states for this action. */
    private function assertTransitionAllowed(Ticket $locked, string $to, string $eventType, ?array $requireFrom): void
    {
        $from = $locked->state;
        if ($from === 'closed') {
            throw new TicketWorkflowException("Ticket #{$locked->id} is closed and immutable. Report a new ticket for a new fault.");
        }
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new TicketWorkflowException("Invalid ticket transition from '{$from}' to '{$to}'.");
        }
        if ($requireFrom !== null && !in_array($from, $requireFrom, true)) {
            throw new TicketWorkflowException("Action '{$eventType}' is not allowed from '{$from}'.");
        }
    }

    /** F18: an SLA pause only counts while waiting, so leaving the waiting state ends it. */
    private function endPauseIfLeavingWaitingState(Ticket $locked, User $actor, string $from, string $to): void
    {
        if ($this->isWaitingState($from) && !$this->isWaitingState($to)) {
            $this->sla->endActivePause($locked, $actor, "Ticket left {$from}");
        }
    }

    private function isWaitingState(string $state): bool
    {
        return in_array($state, self::WAITING_STATES, true);
    }

    private function requireText(?string $value, string $message): void
    {
        if (blank($value)) {
            throw new TicketWorkflowException($message);
        }
    }

    private function validateRepairChecklist(array $checklist): array
    {
        $requiredChecks = array_keys(TicketRepairCloseout::REQUIRED_CHECKS);
        if (array_diff($requiredChecks, array_keys($checklist)) || array_diff(array_keys($checklist), $requiredChecks)) {
            throw new TicketWorkflowException('The repair closeout checklist must include every required check and no unknown checks.');
        }

        foreach ($requiredChecks as $check) {
            if ($checklist[$check] !== true) {
                throw new TicketWorkflowException('Every required repair closeout check must pass before marking the ticket repaired.');
            }
        }

        return $checklist;
    }

    /** F20: work cannot restart while a requested part has not arrived or been cancelled. */
    private function assertNoOpenRequisitions(Ticket $ticket): void
    {
        $open = PartsRequisition::where('ticket_id', $ticket->id)->where('status', 'requested')->orderBy('id')->pluck('id');
        if ($open->isNotEmpty()) {
            throw new TicketWorkflowException(
                "Ticket #{$ticket->id} still waits for parts requisition #" . $open->join(', #')
                . '. Record receipt or cancel it first.'
            );
        }
    }


    /** Keep the caller's instance in step with the persisted row. */
    private function sync(Ticket $ticket, Ticket $locked): Ticket
    {
        $ticket->setRawAttributes($locked->getAttributes(), true);

        return $ticket;
    }


    private function assertSeverity(?string $severity, bool $nullable = false): void
    {
        if ($severity === null && $nullable) {
            return;
        }
        if (!in_array($severity, self::SEVERITIES, true)) {
            throw new TicketWorkflowException("Invalid severity '{$severity}'. Use critical, major or minor.");
        }
    }
}
