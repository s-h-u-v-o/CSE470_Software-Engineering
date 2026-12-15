<?php

namespace App\Services;

use App\Exceptions\PmBookingRejected;
use App\Models\OperatorAuthorization;
use App\Models\PmBooking;
use App\Models\PmPlan;
use App\Models\RosterShift;
use App\Models\User;
use App\Support\RetriesLockConflicts;
use App\Support\Role;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * F15: PM slot booking and rescheduling with a conflict guard.
 *
 * A booking puts one PM plan's work on one engineer for [start, start + duration).
 * Every book and reschedule re-checks, inside the transaction, under row locks:
 *   - the start is not in the past;
 *   - the engineer is a biomedical engineer authorized for the plan's category for the whole slot;
 *   - a roster shift covers the whole slot;
 *   - the slot is inside the category's operating window (config/availability.php, same as F11/F14);
 *   - the plan has no other open booking (one slot per plan);
 *   - the engineer has no overlapping booking (no double-booking).
 *
 * Lock order (brief Section 14): PM plan row, then engineer rows sorted by id
 * (the slot owner), then booking rows, then the audit head last.
 * Concurrent bookers of the same plan or the same engineer wait on those locks,
 * re-check, and all but one are rejected.
 *
 * Every lock is taken before any plain read, and the conflict checks are locking
 * reads. Under MySQL REPEATABLE READ a plain read fixes the transaction's snapshot;
 * a snapshot taken before waiting for the engineer lock would miss the winner's
 * booking. The MySQL race test caught exactly that.
 */
class PmBookingService
{
    use RetriesLockConflicts;

    public function __construct(private AuditChainService $audit)
    {
    }

    public function book(PmPlan $plan, User $engineer, User $actor, CarbonInterface $startsAt): PmBooking
    {
        $this->authorizeFor($actor, $engineer, 'book PM work');
        $start = Carbon::instance($startsAt)->copy()->startOfMinute();

        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($plan, $engineer, $actor, $start) {
            $lockedPlan = PmPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $lockedEngineer = $this->lockEngineers([$engineer->id])[$engineer->id];
            $lockedPlan->load(['asset.category', 'category']); // plain reads only after every lock is held
            $end = $start->copy()->addMinutes(max(1, (int) $lockedPlan->duration_minutes));

            $this->assertBookable($lockedPlan, $lockedEngineer, $start, $end);

            $booking = PmBooking::create([
                'pm_plan_id' => $lockedPlan->id,
                'engineer_id' => $lockedEngineer->id,
                'starts_at' => $start,
                'ends_at' => $end,
                'status' => 'booked',
                'booked_by' => $actor->id,
            ]);
            $this->audit->append('pm.booked', $this->payload($booking), $actor, $booking);

            return $booking;
        }));
    }

    /** Move a booking to a new time and/or engineer. All constraints are checked again. */
    public function reschedule(PmBooking $booking, User $actor, CarbonInterface $newStart, ?User $newEngineer, string $reason): PmBooking
    {
        $this->requireReason($reason, 'reschedule');
        $start = Carbon::instance($newStart)->copy()->startOfMinute();

        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($booking, $actor, $start, $newEngineer, $reason) {
            $lockedPlan = PmPlan::whereKey($booking->pm_plan_id)->lockForUpdate()->firstOrFail();
            $targetId = $newEngineer?->id ?? $booking->engineer_id;
            $engineers = $this->lockEngineers([$booking->engineer_id, $targetId]);
            $old = PmBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $lockedPlan->load(['asset.category', 'category']); // plain reads only after every lock is held
            $old->setRelation('plan', $lockedPlan);

            $this->assertOpen($old);
            $this->authorizeFor($actor, $engineers[$old->engineer_id], 'reschedule this booking');
            $this->authorizeFor($actor, $engineers[$targetId], 'book PM work');

            $end = $start->copy()->addMinutes(max(1, (int) $lockedPlan->duration_minutes));
            $this->assertBookable($lockedPlan, $engineers[$targetId], $start, $end, ignoreBookingId: $old->id);

            $old->update(['status' => 'rescheduled', 'closed_at' => now(), 'closed_by' => $actor->id, 'close_reason' => $reason]);
            $new = PmBooking::create([
                'pm_plan_id' => $lockedPlan->id,
                'engineer_id' => $targetId,
                'starts_at' => $start,
                'ends_at' => $end,
                'status' => 'booked',
                'booked_by' => $actor->id,
                'rescheduled_from_id' => $old->id,
            ]);
            $this->audit->append('pm.rescheduled', $this->payload($new) + [
                'from_booking_id' => $old->id,
                'from_engineer_id' => $old->engineer_id,
                'from_starts_at' => $old->starts_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'reason' => $reason,
            ], $actor, $new);

            return $new;
        }));
    }

    public function cancel(PmBooking $booking, User $actor, string $reason): PmBooking
    {
        $this->requireReason($reason, 'cancel');

        return DB::transaction(function () use ($booking, $actor, $reason) {
            $lockedPlan = PmPlan::whereKey($booking->pm_plan_id)->lockForUpdate()->firstOrFail();
            $engineer = $this->lockEngineers([$booking->engineer_id])[$booking->engineer_id];
            $locked = PmBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('plan', $lockedPlan);

            $this->assertOpen($locked);
            $this->authorizeFor($actor, $engineer, 'cancel this booking');

            $locked->update(['status' => 'cancelled', 'closed_at' => now(), 'closed_by' => $actor->id, 'close_reason' => $reason]);
            $this->audit->append('pm.booking_cancelled', $this->payload($locked) + ['reason' => $reason], $actor, $locked);

            $booking->setRawAttributes($locked->getAttributes(), true);

            return $booking;
        });
    }

    // ---------------------------------------------------------------------

    /** @throws PmBookingRejected */
    private function assertBookable(PmPlan $plan, User $engineer, Carbon $start, Carbon $end, ?int $ignoreBookingId = null): void
    {
        if (!$plan->is_active) {
            throw new PmBookingRejected("PM plan #{$plan->id} is inactive and cannot be booked.");
        }
        if ($start->lt(now()->startOfMinute())) {
            throw new PmBookingRejected('A PM slot cannot start in the past.');
        }
        if (!Role::is($engineer, Role::ENGINEER)) {
            throw new PmBookingRejected("User #{$engineer->id} is not a biomedical engineer.");
        }

        $categoryId = (int) ($plan->asset?->asset_category_id ?? $plan->asset_category_id);
        $categoryName = $plan->asset?->category?->name ?? $plan->category?->name;
        $slot = $this->label($start, $end);

        $authorized = OperatorAuthorization::where('user_id', $engineer->id)
            ->where('asset_category_id', $categoryId)
            ->where('valid_from', '<=', $start)->where('valid_to', '>=', $end)
            ->exists();
        if (!$authorized) {
            throw new PmBookingRejected("{$engineer->name} has no valid authorization for {$categoryName} covering {$slot}.");
        }

        $rostered = RosterShift::where('user_id', $engineer->id)
            ->where('start_time', '<=', $start)->where('end_time', '>=', $end)
            ->exists();
        if (!$rostered) {
            throw new PmBookingRejected("{$engineer->name} has no roster shift covering {$slot}.");
        }

        [$windowStart, $windowEnd] = $this->operatingWindow($categoryName, $start);
        if ($windowStart === null || $start->lt($windowStart) || $end->gt($windowEnd)) {
            $window = $windowStart ? $windowStart->format('H:i') . '-' . $windowEnd->format('H:i') : 'closed that day';
            throw new PmBookingRejected("{$slot} is outside the {$categoryName} maintenance window ({$window}).");
        }

        $planBooking = PmBooking::booked()->where('pm_plan_id', $plan->id)
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->when($plan->last_completed_at, fn ($q) => $q->where('starts_at', '>', $plan->last_completed_at))
            ->orderBy('id')->lockForUpdate()->first();
        if ($planBooking) {
            throw new PmBookingRejected(
                "PM plan #{$plan->id} already has an open booking (#{$planBooking->id}, {$this->label($planBooking->starts_at, $planBooking->ends_at)}). Reschedule that booking instead."
            );
        }

        $clash = PmBooking::booked()->where('engineer_id', $engineer->id)->overlapping($start, $end)
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->orderBy('starts_at')->lockForUpdate()->first();
        if ($clash) {
            throw new PmBookingRejected(
                "{$engineer->name} is already booked {$this->label($clash->starts_at, $clash->ends_at)} (booking #{$clash->id})."
            );
        }
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} the operating window on $day, or [null, null] if closed */
    private function operatingWindow(?string $categoryName, Carbon $day): array
    {
        $config = config('availability', []);
        $schedule = array_merge(
            $config['default'] ?? ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '08:00', 'end' => '18:00'],
            $categoryName ? ($config['categories'][$categoryName] ?? []) : [],
        );
        if (!in_array($day->isoWeekday(), array_map('intval', $schedule['days'] ?? []), true)) {
            return [null, null];
        }

        return [
            $day->copy()->setTimeFromTimeString($schedule['start']),
            $day->copy()->setTimeFromTimeString($schedule['end']),
        ];
    }

    /** @return array<int, User> keyed by id, locked in id order */
    private function lockEngineers(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return User::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
    }

    private function assertOpen(PmBooking $booking): void
    {
        if ($booking->status !== 'booked') {
            throw new PmBookingRejected("Booking #{$booking->id} is {$booking->status} and can no longer change.");
        }
        if ($booking->isDone()) {
            throw new PmBookingRejected("Booking #{$booking->id} is done: the PM was completed after it started.");
        }
    }

    /** Supervisors book anyone; an engineer books only themselves. */
    private function authorizeFor(User $actor, User $engineer, string $action): void
    {
        Role::require($actor, $action, Role::SUPERVISOR, Role::ENGINEER);
        if (Role::is($actor, Role::ENGINEER) && $actor->id !== $engineer->id) {
            throw new PmBookingRejected('Engineers may only book or change their own PM slots; a supervisor books others.');
        }
    }

    private function requireReason(string $reason, string $action): void
    {
        if (trim($reason) === '') {
            throw new PmBookingRejected("A reason is required to {$action} a booking.");
        }
    }

    private function label(CarbonInterface $start, CarbonInterface $end): string
    {
        return $start->format('Y-m-d H:i') . '-' . $end->format('H:i');
    }

    private function payload(PmBooking $booking): array
    {
        return [
            'booking_id' => $booking->id,
            'pm_plan_id' => $booking->pm_plan_id,
            'engineer_id' => $booking->engineer_id,
            'starts_at' => $booking->starts_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'ends_at' => $booking->ends_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
