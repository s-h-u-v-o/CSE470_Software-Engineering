<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * F13: a request to move a PM due date, with its approval decision.
 *
 * The row keeps both the original due date snapshot and, after approval, the
 * revised due date. The plan's stored `next_due_at` is never changed by a
 * deferral, so the original schedule remains visible.
 */
class PmDeferral extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'pm_plan_id',
        'status',
        'reason',
        'original_due_at',
        'requested_revised_due_at',
        'approved_revised_due_at',
        'requested_by',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'original_due_at' => 'datetime',
            'requested_revised_due_at' => 'datetime',
            'approved_revised_due_at' => 'datetime',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PmPlan::class, 'pm_plan_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /** Approved deferrals whose revised date still covers the instant. */
    public function scopeCovering(Builder $query, \DateTimeInterface $at): Builder
    {
        return $query
            ->where('status', self::STATUS_APPROVED)
            ->whereNotNull('approved_revised_due_at')
            ->where('approved_revised_due_at', '>=', $at);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Pending approval',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_REJECTED => 'Rejected',
            default => ucfirst($this->status),
        };
    }

    /** The date the workflow currently treats as the operational deadline. */
    public function effectiveDueAt(): Carbon
    {
        return ($this->approved_revised_due_at ?? $this->requested_revised_due_at)->copy();
    }
}
