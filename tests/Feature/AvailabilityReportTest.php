<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\StatusEvent;
use App\Models\User;
use App\Services\AvailabilityReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AvailabilityReportTest extends TestCase
{
    use RefreshDatabase;

    private AssetCategory $category;

    private Asset $asset;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-09 18:00:00'));

        $this->actor = User::factory()->create();
        $this->category = AssetCategory::create(['name' => 'F11 Category']);
        $this->asset = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'F11 Test Asset',
            'serial_number' => 'F11-001',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->event('commissioned', '2026-10-01 00:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_scheduled_time_is_only_the_operating_calendar_and_unstaffed_time_is_reported(): void
    {
        // Report window is deliberately wider than the 08:00-18:00 calendar.
        $row = $this->report();

        $this->assertSame(600, $row['scheduled_minutes']);
        $this->assertSame(0, $row['planned_minutes']);
        $this->assertSame(0, $row['unplanned_minutes']);
        $this->assertSame(0, $row['unavailable_minutes']);
        $this->assertSame(600, $row['staffing_unavailable_minutes']);
        $this->assertSame(600, $row['service_unavailable_minutes']);
        $this->assertSame('100.00%', $row['equipment_availability']);
        $this->assertSame('0.00%', $row['staffing_availability']);
        $this->assertSame('0.00%', $row['service_availability']);
    }

    public function test_fully_staffed_asset_with_no_downtime_is_fully_available(): void
    {
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 18:00:00');

        $row = $this->report();

        $this->assertSame(600, $row['scheduled_minutes']);
        $this->assertSame(0, $row['staffing_unavailable_minutes']);
        $this->assertSame(0, $row['service_unavailable_minutes']);
        $this->assertSame('100.00%', $row['equipment_availability']);
        $this->assertSame('100.00%', $row['staffing_availability']);
        $this->assertSame('100.00%', $row['service_availability']);
    }

    public function test_planned_downtime_outside_scheduled_time_is_clipped(): void
    {
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 18:00:00');
        $this->downtime('planned', 'pm-window', '2026-11-09 06:00:00', '2026-11-09 10:00:00');

        $row = $this->report();

        // 08:00-10:00 is inside the schedule; 06:00-08:00 is closed time.
        $this->assertSame(600, $row['scheduled_minutes']);
        $this->assertSame(120, $row['planned_minutes']);
        $this->assertSame(0, $row['unplanned_minutes']);
        $this->assertSame(120, $row['unavailable_minutes']);
        $this->assertSame('80.00%', $row['equipment_availability']);
    }

    public function test_overlapping_planned_and_unplanned_downtime_counts_once_as_unplanned(): void
    {
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 18:00:00');
        $this->downtime('planned', 'planned-window', '2026-11-09 10:00:00', '2026-11-09 12:00:00');
        $this->downtime('unplanned', 'repair-window', '2026-11-09 11:00:00', '2026-11-09 11:30:00');

        $row = $this->report();

        $this->assertSame(90, $row['planned_minutes']);
        $this->assertSame(30, $row['unplanned_minutes']);
        $this->assertSame(120, $row['unavailable_minutes']);
        $this->assertSame('80.00%', $row['equipment_availability']);
    }

    public function test_partial_staffing_gap_is_reported_separately_from_equipment_downtime(): void
    {
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 14:00:00');

        $row = $this->report();

        $this->assertSame(600, $row['scheduled_minutes']);
        $this->assertSame(0, $row['unavailable_minutes']);
        $this->assertSame(240, $row['staffing_unavailable_minutes']);
        $this->assertSame(240, $row['service_unavailable_minutes']);
        $this->assertSame('100.00%', $row['equipment_availability']);
        $this->assertSame('60.00%', $row['staffing_availability']);
        $this->assertSame('60.00%', $row['service_availability']);
    }

    public function test_service_unavailability_is_the_union_not_the_sum_of_equipment_and_staffing(): void
    {
        // The operator is off roster exactly while the asset is under repair.
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 09:00:00');
        $this->shift('2026-11-09 10:00:00', '2026-11-09 18:00:00');
        $this->downtime('unplanned', 'repair-window', '2026-11-09 09:00:00', '2026-11-09 10:00:00');

        $row = $this->report();

        $this->assertSame(60, $row['unavailable_minutes']);
        $this->assertSame(60, $row['staffing_unavailable_minutes']);
        $this->assertSame(60, $row['service_unavailable_minutes']);
        $this->assertSame('90.00%', $row['equipment_availability']);
        $this->assertSame('90.00%', $row['staffing_availability']);
        $this->assertSame('90.00%', $row['service_availability']);
    }

    public function test_availability_percentage_floors_to_two_decimal_basis_points(): void
    {
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 18:00:00');
        $this->downtime('unplanned', 'tiny-window', '2026-11-09 08:00:00', '2026-11-09 08:01:00');

        $row = $this->report();

        // 599 / 600 = 99.8333...%, floored to 99.83%.
        $this->assertSame(9983, $row['equipment_availability_bp']);
        $this->assertSame('99.83%', $row['equipment_availability']);
    }

    public function test_closed_weekdays_are_excluded_from_scheduled_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00'));
        config([
            'availability.default' => [
                'days' => [1], // Monday only.
                'start' => '09:00',
                'end' => '17:00',
            ],
        ]);

        $row = app(AvailabilityReport::class)->forAsset(
            $this->asset,
            Carbon::parse('2026-11-06 00:00:00'),
            Carbon::parse('2026-11-10 00:00:00'),
        );

        // Fri, Sat, Sun, and Tue are closed; Monday 09:00-17:00 is 480 minutes.
        $this->assertSame(480, $row['scheduled_minutes']);
        $this->assertSame(480, $row['staffing_unavailable_minutes']);
    }

    public function test_category_operating_calendar_overrides_the_default(): void
    {
        config([
            'availability.categories' => [
                'F11 Category' => [
                    'days' => [1],
                    'start' => '10:00',
                    'end' => '12:00',
                ],
            ],
        ]);

        $row = $this->report();

        $this->assertSame(120, $row['scheduled_minutes']);
        $this->assertStringContainsString('10:00-12:00', $row['schedule']);
    }

    public function test_asset_without_commissioning_event_is_reported_as_not_operational(): void
    {
        $uncommissioned = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'Uncommissioned Asset',
            'serial_number' => 'F11-002',
            'lifecycle_state' => 'installed',
        ]);

        $row = app(AvailabilityReport::class)->forAsset(
            $uncommissioned,
            $this->windowFrom(),
            $this->windowTo(),
        );

        $this->assertFalse($row['operational']);
        $this->assertSame('Not yet commissioned.', $row['note']);
        $this->assertSame(0, $row['scheduled_minutes']);
    }

    public function test_report_rejects_a_window_that_ends_before_it_starts(): void
    {
        $this->expectException(ValidationException::class);

        app(AvailabilityReport::class)->forAsset(
            $this->asset,
            Carbon::parse('2026-11-09 18:00:00'),
            Carbon::parse('2026-11-09 08:00:00'),
        );
    }

    public function test_totals_sum_asset_rows_and_recompute_availability(): void
    {
        $this->authorize($this->actor);
        $this->shift('2026-11-09 08:00:00', '2026-11-09 18:00:00');

        $second = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'F11 Second Asset',
            'serial_number' => 'F11-003',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->event('commissioned', '2026-10-01 00:00:00', asset: $second);

        $report = app(AvailabilityReport::class)->forAssets(
            Asset::query()->orderBy('id')->get(),
            $this->windowFrom(),
            $this->windowTo(),
        );

        $this->assertSame(2, $report['totals']['assets']);
        $this->assertSame(2, $report['totals']['operational_assets']);
        $this->assertSame(1200, $report['totals']['scheduled_minutes']);
        $this->assertSame(0, $report['totals']['unavailable_minutes']);
        $this->assertSame('100.00%', $report['totals']['equipment_availability']);
    }

    public function test_zero_scheduled_time_totals_are_not_applicable_instead_of_zero_percent(): void
    {
        $uncommissioned = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'Crated Asset',
            'serial_number' => 'F11-ZERO-001',
            'lifecycle_state' => 'received_crated',
        ]);

        $report = app(AvailabilityReport::class)->forAssets(
            collect([$uncommissioned]),
            $this->windowFrom(),
            $this->windowTo(),
        );

        $this->assertSame(0, $report['totals']['scheduled_minutes']);
        $this->assertNull($report['totals']['equipment_availability_bp']);
        $this->assertNull($report['totals']['staffing_availability_bp']);
        $this->assertNull($report['totals']['service_availability_bp']);
        $this->assertSame('N/A', $report['totals']['equipment_availability']);
        $this->assertSame('N/A', $report['totals']['staffing_availability']);
        $this->assertSame('N/A', $report['totals']['service_availability']);
    }

    private function report(): array
    {
        return app(AvailabilityReport::class)->forAsset(
            $this->asset,
            $this->windowFrom(),
            $this->windowTo(),
        );
    }

    private function windowFrom(): Carbon
    {
        return Carbon::parse('2026-11-09 00:00:00');
    }

    private function windowTo(): Carbon
    {
        return Carbon::parse('2026-11-09 18:00:00');
    }

    private function authorize(User $user, ?string $from = null, ?string $to = null): void
    {
        OperatorAuthorization::create([
            'user_id' => $user->id,
            'asset_category_id' => $this->category->id,
            'valid_from' => Carbon::parse($from ?? '2026-01-01 00:00:00'),
            'valid_to' => Carbon::parse($to ?? '2027-01-01 00:00:00'),
        ]);
    }

    private function shift(string $start, string $end, ?User $user = null): void
    {
        RosterShift::create([
            'user_id' => ($user ?? $this->actor)->id,
            'start_time' => Carbon::parse($start),
            'end_time' => Carbon::parse($end),
        ]);
    }

    private function downtime(string $cause, string $key, string $start, string $end): void
    {
        $this->event('downtime_started', $start, 'start', $cause, $key);
        $this->event('downtime_ended', $end, 'end', $cause, $key);
    }

    private function event(
        string $state,
        string $at,
        ?string $action = null,
        ?string $cause = null,
        ?string $key = null,
        ?Asset $asset = null
    ): void {
        StatusEvent::create([
            'asset_id' => ($asset ?? $this->asset)->id,
            'previous_state' => null,
            'next_state' => $state,
            'occurred_at' => Carbon::parse($at),
            'recorded_at' => Carbon::parse($at),
            'cause_type' => $cause,
            'downtime_action' => $action,
            'cause_key' => $key,
            'actor_id' => $this->actor->id,
        ]);
    }
}
