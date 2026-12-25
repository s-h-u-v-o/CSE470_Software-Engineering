<?php

namespace App\Services;

use App\Exceptions\TicketWorkflowException;
use App\Models\SlaPause;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Support\LocksTickets;
use App\Support\Role;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * F18: SLA clock with authorized pauses (brief Section 9).
 *
 * - Response clock:   reported -> first assignment.
 * - Resolution clock: reported -> first passed verification.
 * - Elapsed = floor((end - start - merged pause seconds) / 60). Integer arithmetic only.
 * - Breach = elapsed strictly greater than target (equal to target is met).
 * - Targets come from the ticket's current severity (a reclassification
 *   re-evaluates the whole clock against the new severity's policy).
 * - Pauses: supervisor only, only while awaiting_parts / awaiting_vendor,
 *   only if the policy allows; leaving the waiting state ends the pause.
 */
class SlaEngine
{
    use LocksTickets;

    public function __construct(private AuditChainService $audit)
    {
    }

    /** The two SLA clocks every ticket has, in the order they are reported. */
    public const CLOCKS = ['response', 'resolution'];

    public const PAUSE_REASONS = [
        'parts_on_order' => 'Spare parts on order',
        'vendor_visit_pending' => 'Vendor engineer visit pending',
        'vendor_quote_pending' => 'Vendor quotation/approval pending',
        'site_access_unavailable' => 'Site or equipment access unavailable',
    ];

    public function pause(Ticket $ticket, User $actor, string $reasonCode, ?string $note = null): SlaPause
    {
        Role::require($actor, 'pause an SLA clock', Role::SUPERVISOR);
        if (!array_key_exists($reasonCode, self::PAUSE_REASONS)) {
            throw new TicketWorkflowException("Unknown SLA pause reason code '{$reasonCode}'.");
        }

        return DB::transaction(function () use ($ticket, $actor, $reasonCode, $note) {
            $locked = $this->lockTicket($ticket->id);
            $this->assertPausable($locked);

            $now = now();
            $pause = SlaPause::create([
                'ticket_id' => $locked->id,
                'reason_code' => $reasonCode,
                'note' => $note,
                'ticket_state' => $locked->state,
                'paused_at' => $now,
                'paused_by' => $actor->id,
                'paused_by_role' => Role::of($actor),
            ]);
            TicketEvent::record($locked, $actor, 'sla_paused', $locked->state, $locked->state, $reasonCode . ($note ? ": {$note}" : ''));
            $this->audit->append('sla.paused', [
                'ticket_id' => $locked->id,
                'pause_id' => $pause->id,
                'reason_code' => $reasonCode,
                'note' => $note,
            ], $actor, $pause);

            return $pause;
        });
    }

    public function resume(Ticket $ticket, User $actor, ?string $note = null): SlaPause
    {
        Role::require($actor, 'resume an SLA clock', Role::SUPERVISOR);

        return DB::transaction(function () use ($ticket, $actor, $note) {
            $locked = $this->lockTicket($ticket->id);
            $pause = $this->endActivePause($locked, $actor, $note ?? 'Resumed by supervisor');
            if (!$pause) {
                throw new TicketWorkflowException("Ticket #{$locked->id} has no active SLA pause to resume.");
            }

            return $pause;
        });
    }

    /**
     * End the active pause, if any. Must be called inside a transaction that
     * already holds the ticket row lock (TicketService does this on state exit).
     */
    public function endActivePause(Ticket $lockedTicket, User $actor, string $reason): ?SlaPause
    {
        $pause = $this->activePause($lockedTicket);
        if (!$pause) {
            return null;
        }

        $pause->update([
            'resumed_at' => now(),
            'resumed_by' => $actor->id,
            'resumed_by_role' => Role::of($actor),
            'resume_reason' => $reason,
        ]);
        TicketEvent::record($lockedTicket, $actor, 'sla_resumed', $lockedTicket->state, $lockedTicket->state, $reason);
        $this->audit->append('sla.resumed', [
            'ticket_id' => $lockedTicket->id,
            'pause_id' => $pause->id,
            'reason' => $reason,
        ], $actor, $pause);

        return $pause;
    }

    /**
     * Evaluate both SLA clocks at time $at (default now).
     *
     * @return array{severity: ?string, policy: ?SlaPolicy, paused: bool, response: array, resolution: array}
     */
    public function evaluate(Ticket $ticket, ?CarbonInterface $at = null): array
    {
        $at = Carbon::instance($at ?? now());
        $events = TicketEvent::where('ticket_id', $ticket->id)->orderBy('occurred_at')->orderBy('id')->get();
        $pauses = SlaPause::where('ticket_id', $ticket->id)->where('paused_at', '<=', $at)->get();
        $policy = SlaPolicy::forSeverity($ticket->severity);

        $reportedAt = Carbon::instance($ticket->recorded_at);
        $assignedAt = $this->firstEntryInto($events, 'assigned');
        $verifiedAt = $this->firstEntryInto($events, 'verified');
        $intervals = $this->pauseIntervalsAsOf($pauses, $at);
        $paused = $this->isPausedAt($pauses, $at);

        return [
            'severity' => $ticket->severity,
            'policy' => $policy,
            'paused' => $paused,
            'response' => $this->measureClock($reportedAt, $assignedAt, $at, $policy?->response_minutes, $intervals, $paused),
            'resolution' => $this->measureClock($reportedAt, $verifiedAt, $at, $policy?->resolution_minutes, $intervals, $paused),
        ];
    }

    /**
     * Whole minutes between $start and $end, minus the union of pause
     * intervals clipped to [start, end). Floors once, after subtraction.
     *
     * @param  array<int, array{0: CarbonInterface, 1: ?CarbonInterface}>  $pauses
     */
    public function elapsedMinutes(CarbonInterface $start, CarbonInterface $end, array $pauses = []): int
    {
        $windowStart = $start->getTimestamp();
        $windowEnd = $end->getTimestamp();
        if ($windowEnd <= $windowStart) {
            return 0;
        }

        $pausedSeconds = $this->unionSeconds($this->clipToWindow($pauses, $windowStart, $windowEnd));

        return intdiv(($windowEnd - $windowStart) - $pausedSeconds, 60);
    }

    /**
     * Cut each pause to [windowStart, windowEnd) as Unix seconds. An open pause
     * (no end) runs to the window end. Pauses outside the window are dropped.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function clipToWindow(array $pauses, int $windowStart, int $windowEnd): array
    {
        $clipped = [];
        foreach ($pauses as [$pauseStart, $pauseEnd]) {
            $clippedStart = max($windowStart, $pauseStart->getTimestamp());
            $clippedEnd = $pauseEnd === null ? $windowEnd : min($windowEnd, $pauseEnd->getTimestamp());
            if ($clippedEnd > $clippedStart) {
                $clipped[] = [$clippedStart, $clippedEnd];
            }
        }

        return $clipped;
    }

    /** Total length of the union of intervals: overlapping or nested pauses are counted once. */
    private function unionSeconds(array $intervals): int
    {
        usort($intervals, fn ($left, $right) => $left[0] <=> $right[0]);

        $total = 0;
        $runStart = $runEnd = null;
        foreach ($intervals as [$intervalStart, $intervalEnd]) {
            if ($runEnd === null || $intervalStart > $runEnd) {
                $total += $runEnd === null ? 0 : $runEnd - $runStart;
                [$runStart, $runEnd] = [$intervalStart, $intervalEnd];
            } else {
                $runEnd = max($runEnd, $intervalEnd);
            }
        }

        return $total + ($runEnd === null ? 0 : $runEnd - $runStart);
    }

    private function measureClock(Carbon $start, ?CarbonInterface $stoppedAt, Carbon $at, ?int $target, array $pauses, bool $paused): array
    {
        $stopped = $stoppedAt !== null && $stoppedAt->lte($at);
        $end = $stopped ? $stoppedAt : $at;
        $elapsed = $this->elapsedMinutes($start, $end, $pauses);
        $breached = $target !== null && $elapsed > $target;
        $status = $this->clockStatus($target, $stopped, $breached, $paused);

        return [
            'target_minutes' => $target,
            'elapsed_minutes' => $elapsed,
            'remaining_minutes' => $target === null ? null : $target - $elapsed,
            'breached' => $breached,
            'stopped' => $stopped,
            'stopped_at' => $stopped ? $stoppedAt : null,
            'status' => $status,
        ];
    }

    /** Decompose Conditional: which label a clock shows. Checked in this order. */
    private function clockStatus(?int $target, bool $stopped, bool $breached, bool $paused): string
    {
        return match (true) {
            $target === null => 'no_policy',
            $stopped => $breached ? 'breached' : 'met',
            $breached => 'breached',
            $paused => 'paused',
            default => 'running',
        };
    }

    /** When the ticket first moved into $state (events that stay in the same state are ignored). */
    private function firstEntryInto(Collection $events, string $state): ?CarbonInterface
    {
        return $events
            ->first(fn (TicketEvent $event) => $event->to_state === $state && $event->from_state !== $state)
            ?->occurred_at;
    }

    /**
     * Each pause as [start, end], where a pause still open at $at ends at $at.
     *
     * @return list<array{0: CarbonInterface, 1: CarbonInterface}>
     */
    private function pauseIntervalsAsOf(Collection $pauses, Carbon $at): array
    {
        return $pauses->map(fn (SlaPause $pause) => [
            $pause->paused_at,
            $pause->resumed_at && $pause->resumed_at->lte($at) ? $pause->resumed_at : $at,
        ])->all();
    }

    private function isPausedAt(Collection $pauses, Carbon $at): bool
    {
        return $pauses->contains(fn (SlaPause $pause) => $pause->resumed_at === null || $pause->resumed_at->gt($at));
    }

    /** A pause needs: a waiting ticket, a policy that allows it, and no pause already running. */
    private function assertPausable(Ticket $locked): void
    {
        if (!in_array($locked->state, TicketService::WAITING_STATES, true)) {
            throw new TicketWorkflowException(
                "SLA can only be paused while awaiting parts or vendor; ticket #{$locked->id} is '{$locked->state}'."
            );
        }
        $policy = SlaPolicy::forSeverity($locked->severity);
        if (!$policy || !$policy->pause_allowed) {
            throw new TicketWorkflowException(
                "The SLA policy for severity '{$locked->severity}' does not permit pauses."
            );
        }
        if ($this->activePause($locked)) {
            throw new TicketWorkflowException("Ticket #{$locked->id} already has an active SLA pause.");
        }
    }

    private function activePause(Ticket $ticket): ?SlaPause
    {
        return SlaPause::where('ticket_id', $ticket->id)->whereNull('resumed_at')->lockForUpdate()->first();
    }

}
