<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** F15: a booked PM slot. Intervals are half-open: [starts_at, ends_at). */
class PmBooking extends Model
{
    protected $fillable = [
        'pm_plan_id', 'engineer_id', 'starts_at', 'ends_at', 'status', 'booked_by',
        'rescheduled_from_id', 'closed_at', 'closed_by', 'close_reason',
    ];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function plan()
    {
        return $this->belongsTo(PmPlan::class, 'pm_plan_id');
    }

    public function engineer()
    {
        return $this->belongsTo(User::class, 'engineer_id');
    }

    public function bookedBy()
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    public function rescheduledFrom()
    {
        return $this->belongsTo(self::class, 'rescheduled_from_id');
    }

    public function scopeBooked(Builder $query): Builder
    {
        return $query->where('status', 'booked');
    }

    /**
     * Done: the plan's PM was completed after this booking was made (even if the
     * work finished before the booked time), or at/after the booked start.
     */
    public function scopeDone(Builder $query): Builder
    {
        return $query->booked()->whereHas('plan', fn (Builder $plan) => $this->completedForBooking($plan));
    }

    /** Booked and not done: it still holds the plan's slot and the engineer's time. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->booked()->whereDoesntHave('plan', fn (Builder $plan) => $this->completedForBooking($plan));
    }

    /** The SQL form of isDone(). */
    private function completedForBooking(Builder $plan): void
    {
        $plan->where(fn (Builder $q) => $q
            ->whereColumn('pm_plans.last_completed_at', '>=', 'pm_bookings.starts_at')
            ->orWhereColumn('pm_plans.last_completed_at', '>', 'pm_bookings.created_at'));
    }

    /** Booked and overlapping [start, end). Touching intervals do not overlap. */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $start, \DateTimeInterface $end): Builder
    {
        return $query->where('starts_at', '<', $end)->where('ends_at', '>', $start);
    }

    /** Same rule as scopeDone(), for one loaded booking. */
    public function isDone(): bool
    {
        $completed = $this->plan?->last_completed_at;

        return $this->status === 'booked' && $completed !== null
            && ($completed->gte($this->starts_at) || $completed->gt($this->created_at));
    }

    public function displayStatus(): string
    {
        return $this->isDone() ? 'done' : $this->status;
    }
}
