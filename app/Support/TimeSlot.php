<?php

namespace App\Support;

use App\Models\PmPlan;
use Carbon\CarbonInterface;

/**
 * A half-open time interval [start, end), e.g. one booked PM slot.
 * (Introduce Parameter Object: replaces passing $start and $end everywhere.)
 */
final class TimeSlot
{
    public function __construct(
        public readonly CarbonInterface $start,
        public readonly CarbonInterface $end,
    ) {
    }

    /** The slot a PM plan needs when it starts at $start (the plan's duration, at least 1 minute). */
    public static function forPlan(PmPlan $plan, CarbonInterface $start): self
    {
        return new self($start, $start->copy()->addMinutes(max(1, (int) $plan->duration_minutes)));
    }

    /** e.g. "2026-12-15 09:00-10:00", as shown in rejection messages. */
    public function label(): string
    {
        return $this->start->format('Y-m-d H:i') . '-' . $this->end->format('H:i');
    }
}
