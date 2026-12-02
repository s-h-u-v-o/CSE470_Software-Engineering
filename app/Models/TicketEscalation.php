<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketEscalation extends Model
{
    protected $fillable = [
        'ticket_id', 'clock', 'level', 'to_role', 'elapsed_minutes', 'target_minutes',
        'escalated_at', 'acknowledged_at', 'acknowledged_by', 'acknowledgement_note',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'elapsed_minutes' => 'integer',
            'target_minutes' => 'integer',
            'escalated_at' => 'datetime',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function acknowledger()
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }
}
