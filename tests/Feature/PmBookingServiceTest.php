<?php

namespace Tests\Feature;

use App\Exceptions\PmBookingRejected;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\OperatorAuthorization;
use App\Models\PmBooking;
use App\Models\PmPlan;
use App\Models\RosterShift;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\PmBookingService;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * F15: PM slot booking and rescheduling with a conflict guard (single process).
 * The concurrent case is PmBookingConcurrencyTest.
 *
 * Basis: now = Monday 2026-12-14 07:00 UTC. Plans take 60 minutes.
 * Engineers are authorized for Ventilator all month and rostered Tue 15 Dec 08:00-16:00.
 * Default operating window 08:00-18:00 every day.
 */
class PmBookingServiceTest extends TestCase
{
    use RefreshDatabase;

    private PmBookingService $bookings;
    private AssetCategory $vent;
    private AssetCategory $xray;
    private PmPlan $planA;
    private PmPlan $planB;
    private User $eng;
    private User $eng2;
    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 07:00:00');
        config(['availability.default' => ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '08:00', 'end' => '18:00'],
            'availability.categories' => []]);
        $this->bookings = app(PmBookingService::class);

        $this->vent = AssetCategory::create(['name' => 'Ventilator']);
        $this->xray = AssetCategory::create(['name' => 'X-Ray']);
        $this->planA = $this->plan('Vent 01 quarterly PM');
        $this->planB = $this->plan('Vent 02 quarterly PM');

        $this->supervisor = $this->user(Role::SUPERVISOR);
        $this->eng = $this->engineer();
        $this->eng2 = $this->engineer();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- Booking -----------------------------------------------------------

    public function test_booking_stores_the_slot_from_plan_duration_and_is_audited(): void
    {
        $b = $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $this->assertSame(['booked', $this->eng->id, '2026-12-15 09:00', '2026-12-15 10:00'],
            [$b->status, $b->engineer_id, $b->starts_at->format('Y-m-d H:i'), $b->ends_at->format('Y-m-d H:i')]);
        $audit = AuditEntry::where('event_type', 'pm.booked')->sole();
        $this->assertSame($b->id, $audit->payload['booking_id']);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_engineer_cannot_be_double_booked_but_adjacent_slots_are_fine(): void
    {
        $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $this->assertRejected(fn () => $this->book($this->planB, $this->eng, '2026-12-15 09:30'), 'already booked 2026-12-15 09:00-10:00');
        $this->assertRejected(fn () => $this->book($this->planB, $this->eng, '2026-12-15 08:01'), 'already booked');

        $adjacent = $this->book($this->planB, $this->eng, '2026-12-15 10:00');
        $this->assertSame('10:00', $adjacent->starts_at->format('H:i'));
    }

    public function test_one_open_booking_per_plan(): void
    {
        $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $this->assertRejected(fn () => $this->book($this->planA, $this->eng2, '2026-12-15 13:00'), 'already has an open booking');
        $this->assertSame(1, PmBooking::count());
    }

    public function test_slot_cannot_start_in_the_past(): void
    {
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-14 06:59'), 'cannot start in the past');
    }

    public function test_engineer_needs_a_valid_authorization_for_the_category_for_the_whole_slot(): void
    {
        $xrayPlan = $this->plan('X-Ray PM', $this->xray);
        $this->assertRejected(fn () => $this->book($xrayPlan, $this->eng, '2026-12-15 09:00'), 'no valid authorization for X-Ray');

        $short = $this->engineer(authorizedUntil: '2026-12-15 09:30');
        $this->assertRejected(fn () => $this->book($this->planA, $short, '2026-12-15 09:00'), 'no valid authorization for Ventilator');
    }

    public function test_a_roster_shift_must_cover_the_whole_slot(): void
    {
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-15 15:30'), 'no roster shift covering 2026-12-15 15:30-16:30');
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-16 09:00'), 'no roster shift');

        $this->assertSame('15:00', $this->book($this->planA, $this->eng, '2026-12-15 15:00')->starts_at->format('H:i'));
    }

    public function test_slot_must_fit_the_category_maintenance_window(): void
    {
        config(['availability.categories' => ['Ventilator' => ['days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '12:00']]]);
        RosterShift::create(['user_id' => $this->eng->id, 'start_time' => '2026-12-19 08:00', 'end_time' => '2026-12-19 16:00']);

        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-15 08:30'), 'outside the Ventilator maintenance window (09:00-12:00)');
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-15 11:30'), 'outside');
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-19 09:00'), 'closed that day'); // Saturday

        $this->assertSame('11:00', $this->book($this->planA, $this->eng, '2026-12-15 11:00')->starts_at->format('H:i'));
    }

    public function test_inactive_plan_cannot_be_booked(): void
    {
        $this->planA->update(['is_active' => false]);
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng, '2026-12-15 09:00'), 'inactive');
    }

    public function test_who_may_book(): void
    {
        $dept = $this->user(Role::DEPARTMENT_USER);

        $this->assertThrows(fn () => $this->bookings->book($this->planA, $this->eng, $dept, $this->t('2026-12-15 09:00')), AuthorizationException::class);
        $this->assertRejected(fn () => $this->bookings->book($this->planA, $this->eng2, $this->eng, $this->t('2026-12-15 09:00')), 'only book or change their own');
        $this->assertRejected(fn () => $this->bookings->book($this->planA, $this->supervisor, $this->supervisor, $this->t('2026-12-15 09:00')), 'not a biomedical engineer');

        $b = $this->bookings->book($this->planA, $this->eng2, $this->supervisor, $this->t('2026-12-15 09:00'));
        $this->assertSame([$this->eng2->id, $this->supervisor->id], [$b->engineer_id, $b->booked_by]);
    }

    // --- Rescheduling ------------------------------------------------------

    public function test_reschedule_keeps_history_and_is_audited(): void
    {
        $old = $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $new = $this->bookings->reschedule($old, $this->eng, $this->t('2026-12-15 13:00'), null, 'Ward needs the unit in the morning');

        $this->assertSame(['rescheduled', 'Ward needs the unit in the morning', $this->eng->id],
            [$old->fresh()->status, $old->fresh()->close_reason, $old->fresh()->closed_by]);
        $this->assertSame(['booked', $old->id, '13:00', '14:00'],
            [$new->status, $new->rescheduled_from_id, $new->starts_at->format('H:i'), $new->ends_at->format('H:i')]);
        $audit = AuditEntry::where('event_type', 'pm.rescheduled')->sole();
        $this->assertSame([$old->id, $new->id], [$audit->payload['from_booking_id'], $audit->payload['booking_id']]);
    }

    public function test_reschedule_may_overlap_its_own_old_slot(): void
    {
        $old = $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $new = $this->bookings->reschedule($old, $this->eng, $this->t('2026-12-15 09:30'), null, 'Start half an hour later');

        $this->assertSame('09:30', $new->starts_at->format('H:i'));
    }

    public function test_reschedule_revalidates_every_constraint_and_changes_nothing_when_rejected(): void
    {
        $old = $this->book($this->planA, $this->eng, '2026-12-15 09:00');
        $this->book($this->planB, $this->eng, '2026-12-15 12:00');
        $xrayOnly = $this->engineer(category: $this->xray);

        $this->assertRejected(fn () => $this->bookings->reschedule($old, $this->eng, $this->t('2026-12-15 12:30'), null, 'move'), 'already booked');
        $this->assertRejected(fn () => $this->bookings->reschedule($old, $this->eng, $this->t('2026-12-15 15:30'), null, 'move'), 'no roster shift');
        $this->assertRejected(fn () => $this->bookings->reschedule($old, $this->eng, $this->t('2026-12-14 06:00'), null, 'move'), 'in the past');
        $this->assertRejected(fn () => $this->bookings->reschedule($old, $this->supervisor, $this->t('2026-12-15 10:00'), $xrayOnly, 'move'), 'no valid authorization');
        $this->assertRejected(fn () => $this->bookings->reschedule($old, $this->eng, $this->t('2026-12-15 10:00'), null, ' '), 'reason is required');
        $this->assertRejected(fn () => $this->bookings->reschedule($old, $this->eng2, $this->t('2026-12-15 10:00'), null, 'mine now'), 'only book or change their own');

        $this->assertSame('booked', $old->fresh()->status);
        $this->assertSame(2, PmBooking::count());
        $this->assertSame(0, AuditEntry::where('event_type', 'pm.rescheduled')->count());
    }

    public function test_supervisor_can_reassign_to_another_engineer(): void
    {
        $old = $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $new = $this->bookings->reschedule($old, $this->supervisor, $this->t('2026-12-15 09:00'), $this->eng2, 'Eli is on leave');

        $this->assertSame([$this->eng2->id, '09:00'], [$new->engineer_id, $new->starts_at->format('H:i')]);
        $this->assertSame('10:00', $this->book($this->planB, $this->eng, '2026-12-15 09:00')->ends_at->format('H:i'), 'old engineer is free again');
    }

    // --- Cancel and completion ----------------------------------------------

    public function test_cancel_frees_the_slot_and_closed_bookings_cannot_change(): void
    {
        $b = $this->book($this->planA, $this->eng, '2026-12-15 09:00');

        $this->bookings->cancel($b, $this->eng, 'Asset out on loan');

        $this->assertSame('cancelled', $b->fresh()->status);
        $this->assertRejected(fn () => $this->bookings->reschedule($b, $this->eng, $this->t('2026-12-15 11:00'), null, 'x'), 'is cancelled');
        $this->assertRejected(fn () => $this->bookings->cancel($b, $this->eng, 'again'), 'is cancelled');
        $this->assertSame('booked', $this->book($this->planA, $this->eng, '2026-12-15 09:00')->status);
        $this->assertSame(1, AuditEntry::where('event_type', 'pm.booking_cancelled')->count());
    }

    public function test_completed_pm_closes_the_booking_cycle(): void
    {
        $b = $this->book($this->planA, $this->eng, '2026-12-15 09:00');
        Carbon::setTestNow('2026-12-15 10:05');
        app(PmService::class)->complete($this->planA, now());

        $this->assertSame('done', $b->fresh()->displayStatus());
        $this->assertRejected(fn () => $this->bookings->reschedule($b->fresh(), $this->eng, $this->t('2026-12-15 13:00'), null, 'x'), 'is done');
        $this->assertSame('booked', $this->book($this->planA, $this->eng, '2026-12-15 13:00')->status, 'next cycle can be booked');
    }

    public function test_pm_finished_before_its_booked_time_frees_the_plan_and_the_engineer(): void
    {
        $b = $this->book($this->planA, $this->eng, '2026-12-15 09:00');
        Carbon::setTestNow('2026-12-14 12:00');
        app(PmService::class)->complete($this->planA, now());

        $this->assertSame('done', $b->fresh()->displayStatus());
        $this->assertSame([$b->id], PmBooking::done()->pluck('id')->all());
        $this->assertSame('booked', $this->book($this->planB, $this->eng, '2026-12-15 09:00')->status, 'engineer is free again');
        $this->assertSame('booked', $this->book($this->planA, $this->eng, '2026-12-15 11:00')->status, 'next cycle can be booked');
        $this->assertRejected(fn () => $this->book($this->planA, $this->eng2, '2026-12-15 13:00'), 'already has an open booking');
    }

    public function test_recording_an_older_completion_late_does_not_close_a_new_booking(): void
    {
        $b = $this->book($this->planA, $this->eng, '2026-12-15 09:00');
        app(PmService::class)->complete($this->planA, now()->subDays(3));

        $this->assertFalse($b->fresh()->isDone());
        $this->assertSame(1, PmBooking::open()->count());
    }

    public function test_maintenance_on_a_retired_machine_cannot_be_booked_or_moved(): void
    {
        $b = $this->book($this->planA, $this->eng, '2026-12-15 09:00');
        $this->planA->asset->update(['lifecycle_state' => 'retired']);
        $this->planB->asset->update(['lifecycle_state' => 'retired']);

        $this->assertRejected(fn () => $this->book($this->planB, $this->eng, '2026-12-15 11:00'), 'is retired');
        $this->assertRejected(fn () => $this->bookings->reschedule($b, $this->eng, $this->t('2026-12-15 12:00'), null, 'later'), 'is retired');
        $this->assertSame('cancelled', $this->bookings->cancel($b, $this->eng, 'Machine retired')->status, 'can still be cancelled');
    }

    // ------------------------------------------------------------------------

    private function book(PmPlan $plan, User $engineer, string $start): PmBooking
    {
        return $this->bookings->book($plan, $engineer, $engineer, $this->t($start));
    }

    private function assertRejected(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail("Expected rejection containing: {$message}");
        } catch (PmBookingRejected $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function t(string $time): Carbon
    {
        return Carbon::parse($time, 'UTC');
    }

    private function plan(string $name, ?AssetCategory $category = null): PmPlan
    {
        $category ??= $this->vent;
        $asset = Asset::create(['asset_category_id' => $category->id, 'name' => $name . ' asset',
            'serial_number' => 'SN-' . uniqid(), 'lifecycle_state' => 'commissioned']);

        return app(PmService::class)->createPlan($asset, null, $name, 90, now()->subDays(80));
    }

    private function engineer(?AssetCategory $category = null, string $authorizedUntil = '2026-12-31 23:59'): User
    {
        $user = $this->user(Role::ENGINEER);
        OperatorAuthorization::create(['user_id' => $user->id, 'asset_category_id' => ($category ?? $this->vent)->id,
            'valid_from' => '2026-12-01 00:00', 'valid_to' => $authorizedUntil]);
        RosterShift::create(['user_id' => $user->id, 'start_time' => '2026-12-15 08:00', 'end_time' => '2026-12-15 16:00']);

        return $user;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
