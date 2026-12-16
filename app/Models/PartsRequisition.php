<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F20: a spare-parts request for one ticket. Open while status is "requested". */
class PartsRequisition extends Model
{
    protected $fillable = [
        'ticket_id', 'part_name', 'part_number', 'quantity', 'reason', 'status',
        'requested_by', 'requested_at', 'closed_at', 'closed_by', 'close_note',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'requested_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return $this->status === 'requested';
    }
}
