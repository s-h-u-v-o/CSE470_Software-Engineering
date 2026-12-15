<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * F21: one vendor service visit.
 * Response = called -> arrived. Resolution = called -> closed, for resolved visits only.
 * Both in whole minutes, rounded down.
 */
class VendorServiceLog extends Model
{
    protected $fillable = [
        'vendor_id', 'ticket_id', 'called_at', 'called_by', 'arrived_at', 'technician',
        'arrival_recorded_by', 'outcome', 'closed_at', 'closed_by', 'notes',
    ];

    protected function casts(): array
    {
        return ['called_at' => 'datetime', 'arrived_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function responseMinutes(): ?int
    {
        return $this->arrived_at ? intdiv($this->arrived_at->getTimestamp() - $this->called_at->getTimestamp(), 60) : null;
    }

    public function resolutionMinutes(): ?int
    {
        return $this->outcome === 'resolved' && $this->closed_at
            ? intdiv($this->closed_at->getTimestamp() - $this->called_at->getTimestamp(), 60)
            : null;
    }
}
