<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class TicketRepairCloseout extends Model
{
    public const REQUIRED_CHECKS = [
        'repair_completed' => 'Repair work completed',
        'functional_test_passed' => 'Functional test passed',
        'safety_checks_passed' => 'Applicable safety checks passed',
        'work_area_restored' => 'Equipment reassembled and work area restored',
    ];

    protected $fillable = [
        'ticket_id', 'repairer_id', 'checklist', 'notes', 'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'checklist' => 'array',
            'submitted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Repair closeout records are append-only.'));
        static::deleting(fn () => throw new LogicException('Repair closeout records are append-only.'));
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function repairer()
    {
        return $this->belongsTo(User::class, 'repairer_id');
    }
}
