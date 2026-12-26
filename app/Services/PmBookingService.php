<?php

namespace App\Services;

use App\Exceptions\PmBookingRejected;
use App\Models\OperatorAuthorization;
use App\Models\PmBooking;
use App\Models\PmPlan;
use App\Models\RosterShift;
use App\Models\User;
use App\Support\AuditTimestamp;
use App\Support\RetriesLockConflicts;
use App\Support\Role;
use App\Support\TimeSlot;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * F15: PM slot booking and rescheduling with a conflict guard.
 *
 * A booking puts one PM plan's work on one engineer for [start, start + duration).
 * Every book and reschedule re-checks, inside the transaction, under row locks:
 *   - the machine is not retired;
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
        $start = $this->toWholeMinute($startsAt);

        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($plan, $engineer, $actor, $start) {
            $lockedPlan = $this->lockPlan($plan->id);
            $lockedEngineer = $this->lockEngineers([$engineer->id])[$engineer->id];
            $lockedPlan->load(['asset.category', 'category']); // plain reads only after every lock is held
            $slot = TimeSlot::forPlan($lockedPlan, $start);

            $this->assertBookable($lockedPlan, $lockedEngineer, $slot);

            $booking = $this->createBooking($lockedPlan, $lockedEngineer->id, $slot, $actor);
            $this->audit->append('pm.booked', $this->payload($booking), $actor, $booking);

            return $booking;
        }));
    }

    /** Move a booking to a new time and/or engineer. All constraints are checked again. */
    public function reschedule(PmBooking $booking, User $actor, CarbonInterface $newStart, ?User $newEngineer, string $reason): PmBooking
    {
        $this->requireReason($reason, 'reschedule');
        $start = $this->toWholeMinute($newStart);

        return $this->retryOnLockConflict(fn () => DB::transaction(function () use ($booking, $actor, $start, $newEngineer, $reason) {
            $lockedPlan = $this->lockPlan($booking->pm_plan_id);
            $targetId = $newEngineer?->id ?? $booking->engineer_id;
            $engineers = $this->lockEngineers([$booking->engineer_id, $targetId]);
            $old = PmBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $lockedPlan->load(['asset.category', 'category']); // plain reads only after every lock is held
            $old->setRelation('plan', $lockedPlan);

            $this->assertOpen($old);
            $this->authorizeFor($actor, $engineers[$old->engineer_id], 'reschedule this booking');
            $this->authorizeFor($actor, $engineers[$targetId], 'book PM work');

            $slot = TimeSlot::forPlan($lockedPlan, $start);
            $this->assertBookable($lockedPlan, $engineers[$targetId], $slot, ignoreBookingId: $old->id);

            $this->closeBooking($old, 'rescheduled', $actor, $reason);
            $new = $this->createBooking($lockedPlan, $targetId, $slot, $actor, rescheduledFromId: $old->id);
            $this->audit->append('pm.rescheduled', $this->payload($new) + [
                'from_booking_id' => $old->id,
                'from_engineer_id' => $old->engineer_id,
                'from_starts_at' => AuditTimestamp::format($old->starts_at),
                'reason' => $reason,
            ], $actor, $new);

            return $new;
        }));
    }

    public function cancel(PmBooking $booking, User $actor, string $reason): PmBooking
    {
        $this->requireReason($reason, 'cancel');

        return DB::transaction(function () use ($booking, $actor, $reason) {
            $lockedPlan = $this->lockPlan($booking->pm_plan_id);
            $engineer = $this->lockEngineers([$booking->engineer_id])[$booking->engineer_id];
            $locked = PmBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('plan', $lockedPlan);

            $this->assertOpen($locked);
            $this->authorizeFor($actor, $engineer, 'cancel this booking');

            $this->closeBooking($locked, 'cancelled', $actor, $reason);
            $this->audit->append('pm.booking_cancelled', $this->payload($locked) + ['reason' => $reason], $actor, $locked);

            $booking->setRawAttributes($locked->getAttributes(), true);

            return $booking;
        });
    }

    // ---------------------------------------------------------------------
    // The conflict guard: every rule a slot must pass, checked in this order.

    /** @throws PmBookingRejected */
    private function assertBookable(PmPlan $plan, User $engineer, TimeSlot $slot, ?int $ignoreBookingId = null): void
    {
        $this->assertPlanActive($plan);
        $this->assertMachineNotRetired($plan);
        $this->assertNotInPast($slot);
        $this->assertIsEngineer($engineer);
        $this->assertAuthorizedForCategory($plan, $engineer, $slot);
        $this->assertRostered($engineer, $slot);
        $this->assertInsideMaintenanceWindow($plan, $slot);
        $this->assertPlanHasNoOpenBooking($plan, $ignoreBookingId);
        $this->assertEngineerIsFree($engineer, $slot, $ignoreBookingId);
    }

    private function assertPlanActive(PmPlan $plan): void
    {
        if (!$plan->is_active) {
            throw new PmBookingRejected("PM plan #{$plan->id} is inactive and cannot be booked.");
        }
    }

    private function assertMachineNotRetired(PmPlan $plan): void
    {
        if ($plan->asset?->lifecycle_state === 'retired') {
            throw new PmBookingRejected("{$plan->asset->name} is retired, so its maintenance cannot be booked.");
        }
    }

    private function assertNotInPast(TimeSlot $slot): void
    {
        if ($slot->start->lt(now()->startOfMinute())) {
            throw new PmBookingRejected('A PM slot cannot start in the past.');
        }
    }

    private function assertIsEngineer(User $engineer): void
    {
        if (!Role::is($engineer, Role::ENGINEER)) {
            throw new PmBookingRejected("User #{$engineer->id} is not a biomedical engineer.");
        }
    }

    private function assertAuthorizedForCategory(PmPlan $plan, User $engineer, TimeSlot $slot): void
    {
        $authorized = OperatorAuthorization::where('user_id', $engineer->id)
            ->where('asset_category_id', $this->categoryId($plan))
            ->where('valid_from', '<=', $slot->start)->where('valid_to', '>=', $slot->end)
            ->exists();
        if (!$authorized) {
            throw new PmBookingRejected("{$engineer->name} has no valid authorization for {$this->categoryName($plan)} covering {$slot->label()}.");
        }
    }

    private function assertRostered(User $engineer, TimeSlot $slot): void
    {
        $rostered = RosterShift::where('user_id', $engineer->id)
            ->where('start_time', '<=', $slot->start)->where('end_time', '>=', $slot->end)
            ->exists();
        if (!$rostered) {
            throw new PmBookingRejected("{$engineer->name} has no roster shift covering {$slot->label()}.");
        }
    }

    private function assertInsideMaintenanceWindow(PmPlan $plan, TimeSlot $slot): void
    {
        $categoryName = $this->categoryName($plan);
        [$windowStart, $windowEnd] = $this->operatingWindow($categoryName, $slot->start);
        if ($windowStart === null || $slot->start->lt($windowStart) || $slot->end->gt($windowEnd)) {
            $window = $windowStart ? $windowStart->format('H:i') . '-' . $windowEnd->format('H:i') : 'closed that day';
            throw new PmBookingRejected("{$slot->label()} is outside the {$categoryName} maintenance window ({$window}).");
        }
    }

    /** One open booking per plan. Done bookings do not count (see PmBooking::scopeDone). */
    private function assertPlanHasNoOpenBooking(PmPlan $plan, ?int $ignoreBookingId): void
    {
        $planBooking = PmBooking::open()->where('pm_plan_id', $plan->id)
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->orderBy('id')->lockForUpdate()->first();
        if ($planBooking) {
            $existing = new TimeSlot($planBooking->starts_at, $planBooking->ends_at);
            throw new PmBookingRejected(
                "PM plan #{$plan->id} already has an open booking (#{$planBooking->id}, {$existing->label()}). Reschedule that booking instead."
            );
        }
    }

    /** No double-booking: the engineer has no other open booking overlapping this slot. */
    private function assertEngineerIsFree(User $engineer, TimeSlot $slot, ?int $ignoreBookingId): void
    {
        $clash = PmBooking::open()->where('engineer_id', $engineer->id)->overlapping($slot->start, $slot->end)
            ->when($ignoreBookingId, fn ($q) => $q->whereKeyNot($ignoreBookingId))
            ->orderBy('starts_at')->lockForUpdate()->first();
        if ($clash) {
            $taken = new TimeSlot($clash->starts_at, $clash->ends_at);
            throw new PmBookingRejected(
                "{$engineer->name} is already booked {$taken->label()} (booking #{$clash->id})."
            );
        }
    }

    // ---------------------------------------------------------------------

    /** @return array{0: ?Carbon, 1: ?Carbon} the operating window on $day, or [null, null] if closed */
    private function operatingWindow(?string $categoryName, CarbonInterface $day): array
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

    /** The plan targets one asset or one category; either way, this is the category. */
    private function categoryId(PmPlan $plan): int
    {
        return (int) ($plan->asset?->asset_category_id ?? $plan->asset_category_id);
    }

    private function categoryName(PmPlan $plan): ?string
    {
        return $plan->asset?->category?->name ?? $plan->category?->name;
    }

    private function lockPlan(int $planId): PmPlan
    {
        return PmPlan::whereKey($planId)->lockForUpdate()->firstOrFail();
    }

    /** @return array<int, User> keyed by id, locked in id order */
    private function lockEngineers(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return User::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
    }

    private function createBooking(PmPlan $plan, int $engineerId, TimeSlot $slot, User $actor, ?int $rescheduledFromId = null): PmBooking
    {
        $attributes = [
            'pm_plan_id' => $plan->id,
            'engineer_id' => $engineerId,
            'starts_at' => $slot->start,
            'ends_at' => $slot->end,
            'status' => 'booked',
            'booked_by' => $actor->id,
        ];
        if ($rescheduledFromId !== null) {
            $attributes['rescheduled_from_id'] = $rescheduledFromId;
        }

        return PmBooking::create($attributes);
    }

    /** Rescheduled and cancelled bookings keep their row, with who closed it, when and why. */
    private function closeBooking(PmBooking $booking, string $status, User $actor, string $reason): void
    {
        $booking->update(['status' => $status, 'closed_at' => now(), 'closed_by' => $actor->id, 'close_reason' => $reason]);
    }

    private function assertOpen(PmBooking $booking): void
    {
        if ($booking->status !== 'booked') {
            throw new PmBookingRejected("Booking #{$booking->id} is {$booking->status} and can no longer change.");
        }
        if ($booking->isDone()) {
            throw new PmBookingRejected("Booking #{$booking->id} is done: this maintenance has already been completed.");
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

    private function toWholeMinute(CarbonInterface $time): Carbon
    {
        return Carbon::instance($time)->copy()->startOfMinute();
    }

    private function payload(PmBooking $booking): array
    {
        return [
            'booking_id' => $booking->id,
            'pm_plan_id' => $booking->pm_plan_id,
            'engineer_id' => $booking->engineer_id,
            'starts_at' => AuditTimestamp::format($booking->starts_at),
            'ends_at' => AuditTimestamp::format($booking->ends_at),
        ];
    }
}
