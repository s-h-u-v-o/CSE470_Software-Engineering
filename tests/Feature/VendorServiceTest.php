<?php

namespace Tests\Feature;

use App\Exceptions\VendorLogRejected;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorServiceLog;
use App\Services\AuditChainService;
use App\Services\VendorService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * F21: vendor service log and scorecard. Basis: now = 2026-12-15 18:00 UTC,
 * min_sample = 3 for these tests. All hand-calculated values are in minutes.
 */
class VendorServiceTest extends TestCase
{
    use RefreshDatabase;

    private VendorService $vendors;
    private User $engineer;
    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 18:00:00');
        config(['vendors.min_sample' => 3]);
        $this->vendors = app(VendorService::class);
        $this->engineer = $this->user(Role::ENGINEER);
        $this->supervisor = $this->user(Role::SUPERVISOR);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- Logging -----------------------------------------------------------

    public function test_a_visit_records_call_arrival_and_outcome_with_derived_times(): void
    {
        $vendor = $this->vendors->createVendor($this->supervisor, 'MedServe Ltd', '01700-000000');
        $ticket = $this->ticket();

        $log = $this->vendors->logCall($vendor, $this->engineer, $this->t('09:00'), $ticket, 'Tube arcing');
        $this->vendors->recordArrival($log, $this->engineer, $this->t('11:45:59'), 'R. Karim');
        $this->vendors->recordOutcome($log, $this->engineer, 'resolved', $this->t('14:10'), 'Tube replaced');

        $log = $log->fresh();
        $this->assertSame([$ticket->id, 'resolved', 'R. Karim'], [$log->ticket_id, $log->outcome, $log->technician]);
        $this->assertSame(165, $log->responseMinutes(), '09:00 -> 11:45 (seconds dropped)');
        $this->assertSame(310, $log->resolutionMinutes(), '09:00 -> 14:10');
        $this->assertSame("Tube arcing\nTube replaced", $log->notes);
        $this->assertSame(['vendor.created', 'vendor.called', 'vendor.arrived', 'vendor.visit_closed'],
            AuditEntry::orderBy('sequence')->pluck('event_type')->all());
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_not_resolved_visit_has_response_but_no_resolution_time(): void
    {
        $log = $this->visit($this->vendor('A'), '09:00', '10:00', 'not_resolved', '11:00');

        $this->assertSame([60, null], [$log->responseMinutes(), $log->resolutionMinutes()]);
    }

    public function test_times_must_be_in_order_not_in_future_and_recorded_once(): void
    {
        $log = $this->vendors->logCall($this->vendor('A'), $this->engineer, $this->t('09:00'));

        $this->assertRejected(fn () => $this->vendors->logCall($this->vendor('B'), $this->engineer, $this->t('18:01')), 'cannot be in the future');
        $this->assertRejected(fn () => $this->vendors->recordOutcome($log, $this->engineer, 'resolved', $this->t('10:00')), 'arrival for visit');
        $this->assertRejected(fn () => $this->vendors->recordArrival($log, $this->engineer, $this->t('08:59')), 'cannot be before the call');
        $this->vendors->recordArrival($log, $this->engineer, $this->t('09:30'));
        $this->assertRejected(fn () => $this->vendors->recordArrival($log, $this->engineer, $this->t('09:40')), 'already recorded');
        $this->assertRejected(fn () => $this->vendors->recordOutcome($log, $this->engineer, 'resolved', $this->t('09:29')), 'cannot be before the arrival');
        $this->assertRejected(fn () => $this->vendors->recordOutcome($log, $this->engineer, 'maybe', $this->t('10:00')), "'resolved' or 'not_resolved'");
        $this->vendors->recordOutcome($log, $this->engineer, 'resolved', $this->t('10:00'));
        $this->assertRejected(fn () => $this->vendors->recordOutcome($log, $this->engineer, 'not_resolved', $this->t('11:00')), 'already closed');
    }

    public function test_vendor_rules_and_roles(): void
    {
        $this->vendors->createVendor($this->supervisor, 'MedServe Ltd');

        $this->assertRejected(fn () => $this->vendors->createVendor($this->supervisor, 'medserve ltd'), 'already exists');
        $this->assertRejected(fn () => $this->vendors->createVendor($this->supervisor, '  '), 'name is required');
        $this->assertThrows(fn () => $this->vendors->createVendor($this->engineer, 'Other'), AuthorizationException::class);
        $this->assertThrows(fn () => $this->vendors->logCall(Vendor::first(), $this->user(Role::AUDITOR), $this->t('09:00')), AuthorizationException::class);

        $inactive = $this->vendor('Old Co');
        $inactive->update(['is_active' => false]);
        $this->assertRejected(fn () => $this->vendors->logCall($inactive, $this->engineer, $this->t('09:00')), 'inactive');
    }

    // --- Scorecard -----------------------------------------------------------

    public static function medianCases(): array
    {
        return [
            'empty' => [[], null],
            'one' => [[40], 40],
            'odd unsorted' => [[90, 10, 30], 30],
            'even exact' => [[10, 20, 30, 40], 25],
            'even floors' => [[10, 21], 15],
            'duplicates' => [[5, 5, 5, 100], 5],
        ];
    }

    #[DataProvider('medianCases')]
    public function test_integer_median(array $values, ?int $expected): void
    {
        $this->assertSame($expected, VendorService::median($values));
    }

    public function test_scorecard_is_computed_from_records_only(): void
    {
        $a = $this->vendor('Alpha Imaging');
        // response 30, 60, 120 -> median 60; resolution (resolved only) 90, 180 -> median 135
        $this->visit($a, '08:00', '08:30', 'resolved', '09:30');
        $this->visit($a, '09:00', '10:00', 'resolved', '12:00');
        $this->visit($a, '10:00', '12:00', 'not_resolved', '13:00');
        $this->vendors->logCall($a, $this->engineer, $this->t('16:00')); // open, awaiting arrival

        $row = $this->row('Alpha Imaging');

        $this->assertSame([4, 1, 1, 2, 1, 3], [$row['calls'], $row['awaiting_arrival'], $row['open'], $row['resolved'], $row['not_resolved'], $row['finished']]);
        $this->assertSame([60, 120, 135], [$row['median_response_minutes'], $row['max_response_minutes'], $row['median_resolution_minutes']]);
        $this->assertTrue($row['sample_sufficient']);
        $this->assertSame(66, $row['resolution_rate_percent'], '2 of 3 = 66% (floored)');
    }

    public function test_small_samples_get_no_rate_and_no_rank(): void
    {
        $tiny = $this->vendor('Tiny Co');
        $this->visit($tiny, '08:00', '08:05', 'resolved', '08:10');
        $this->visit($tiny, '09:00', '09:05', 'resolved', '09:10');

        $row = $this->row('Tiny Co');

        $this->assertFalse($row['sample_sufficient']);
        $this->assertNull($row['resolution_rate_percent']);
        $this->assertNull($row['rank']);
        $this->assertSame(5, $row['median_response_minutes'], 'raw figures are still shown');
    }

    public function test_ranking_needs_two_qualifying_vendors_and_skips_small_samples(): void
    {
        $fast = $this->vendor('Fast Fix');
        $slow = $this->vendor('Slow Service');
        $tiny = $this->vendor('Tiny Co');
        foreach (['08:00', '09:00', '10:00'] as $call) {
            $this->visit($slow, $call, Carbon::parse($call)->addMinutes(90)->format('H:i'), 'resolved', '15:00');
        }
        $this->visit($tiny, '08:00', '08:01', 'resolved', '08:02'); // fastest, but only one visit

        $this->assertFalse($this->vendors->scorecard()['ranked'], 'only one vendor qualifies');

        foreach (['08:00', '09:00', '10:00'] as $call) {
            $this->visit($fast, $call, Carbon::parse($call)->addMinutes(20)->format('H:i'), 'resolved', '12:00');
        }
        $card = $this->vendors->scorecard();

        $this->assertTrue($card['ranked']);
        $this->assertSame([1, 2, null], [$this->row('Fast Fix')['rank'], $this->row('Slow Service')['rank'], $this->row('Tiny Co')['rank']]);
    }

    public function test_scorecard_window_filters_by_call_time(): void
    {
        $a = $this->vendor('Alpha Imaging');
        $this->visit($a, '08:00', '08:30', 'resolved', '09:00');
        $this->visit($a, '13:00', '13:10', 'resolved', '13:20');

        $card = $this->vendors->scorecard($this->t('12:00'), $this->t('18:00'));

        $this->assertSame([1, 10], [$card['rows'][0]['calls'], $card['rows'][0]['median_response_minutes']]);
    }

    // ------------------------------------------------------------------------

    private function row(string $vendorName): array
    {
        return collect($this->vendors->scorecard()['rows'])->first(fn ($r) => $r['vendor']->name === $vendorName);
    }

    private function visit(Vendor $vendor, string $called, string $arrived, string $outcome, string $closed): VendorServiceLog
    {
        $log = $this->vendors->logCall($vendor, $this->engineer, $this->t($called));
        $this->vendors->recordArrival($log, $this->engineer, $this->t($arrived));
        $this->vendors->recordOutcome($log, $this->engineer, $outcome, $this->t($closed));

        return $log->fresh();
    }

    private function vendor(string $name): Vendor
    {
        return $this->vendors->createVendor($this->supervisor, $name);
    }

    private function ticket(): Ticket
    {
        $category = AssetCategory::firstOrCreate(['name' => 'X-Ray']);
        $asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'X-Ray 09',
            'serial_number' => 'XR-VEND-' . uniqid(), 'lifecycle_state' => 'commissioned']);

        return Ticket::create(['asset_id' => $asset->id, 'reported_by' => $this->engineer->id, 'assigned_to' => $this->engineer->id,
            'state' => 'awaiting_vendor', 'severity' => 'major', 'description' => 'Tube arcing',
            'occurred_at' => now(), 'recorded_at' => now()]);
    }

    private function t(string $time): Carbon
    {
        return Carbon::parse('2026-12-15 ' . (strlen($time) === 5 ? "{$time}:00" : $time), 'UTC');
    }

    private function assertRejected(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail("Expected rejection containing: {$message}");
        } catch (VendorLogRejected $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
