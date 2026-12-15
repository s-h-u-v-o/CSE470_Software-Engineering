<?php

namespace App\Console\Commands;

use App\Exceptions\PmBookingRejected;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmBookingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * F15: book a PM slot from a separate process (used by the booking race test).
 * Exit 0 = booked, 1 = rejected. Prints one JSON line.
 */
class BookPmSlotCommand extends Command
{
    protected $signature = 'pm:book {plan : PM plan id} {engineer : Engineer user id} {start : Slot start, e.g. "2026-12-16 09:00"}
        {--actor= : User making the booking (defaults to the engineer)}
        {--start-at= : Unix time (float) to wait for, so racing processes start together}';

    protected $description = 'Book a PM slot for an engineer (transactional, conflict-guarded).';

    public function handle(PmBookingService $bookings): int
    {
        if ($startAt = (float) $this->option('start-at')) {
            while (($wait = $startAt - microtime(true)) > 0) {
                usleep((int) min($wait * 1_000_000, 50_000));
            }
        }

        try {
            $engineer = User::findOrFail((int) $this->argument('engineer'));
            $actor = $this->option('actor') ? User::findOrFail((int) $this->option('actor')) : $engineer;
            $booking = $bookings->book(
                PmPlan::findOrFail((int) $this->argument('plan')), $engineer, $actor, Carbon::parse($this->argument('start')),
            );
            $this->line(json_encode(['booked' => true, 'booking_id' => $booking->id,
                'pm_plan_id' => $booking->pm_plan_id, 'engineer_id' => $booking->engineer_id]));

            return self::SUCCESS;
        } catch (PmBookingRejected|AuthorizationException $e) {
            $this->line(json_encode(['booked' => false, 'reason' => $e->getMessage()]));

            return self::FAILURE;
        }
    }
}
