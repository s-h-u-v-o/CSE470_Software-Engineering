<?php

namespace App\Models;

use App\Support\Role;
use App\Support\SeverityChange;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only ticket history. Posted events are never edited or deleted. */
class TicketEvent extends Model
{
    protected $fillable = [
        'ticket_id', 'event_type', 'from_state', 'to_state', 'from_severity', 'to_severity',
        'actor_id', 'actor_role', 'reason', 'occurred_at', 'recorded_at',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'recorded_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ticket events are append-only.'));
        static::deleting(fn () => throw new LogicException('Ticket events are append-only.'));
    }

    /**
     * Append one history row for a ticket, stamped with the actor's role and the current time.
     * Shared by TicketService (workflow steps) and SlaEngine (pause / resume).
     */
    public static function record(
        Ticket $ticket,
        User $actor,
        string $type,
        ?string $fromState,
        ?string $toState,
        ?string $reason,
        ?SeverityChange $severity = null,
    ): self {
        $now = now();

        return static::create([
            'ticket_id' => $ticket->id,
            'event_type' => $type,
            'from_state' => $fromState,
            'to_state' => $toState,
            'from_severity' => $severity?->from,
            'to_severity' => $severity?->to,
            'actor_id' => $actor->id,
            'actor_role' => Role::of($actor),
            'reason' => $reason,
            'occurred_at' => $now,
            'recorded_at' => $now,
        ]);
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
