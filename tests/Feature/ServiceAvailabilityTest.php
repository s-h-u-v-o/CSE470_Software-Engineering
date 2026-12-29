<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetHold;
use App\Models\CalibrationRecord;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\Ticket;
use App\Models\User;
use App\Services\StaffingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F09: service availability is technical readiness AND staffing readiness. */
class ServiceAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private StaffingService $service;

    private AssetCategory $category;

    private Asset $asset;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $this->service = app(StaffingService::class);
        $this->category = AssetCategory::create(['name' => 'X-Ray']);
        $this->actor = User::factory()->create();
        $this->asset = $this->asset('X-Ray 01', 'SN-XR-F09-AVAIL-001', 'commissioned');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_service_is_available_when_technically_ready_and_staffed(): void
    {
        $this->staffAsset();

        $result = $this->service->availabilityFor($this->asset);

        $this->assertTrue($result['service_available']);
        $this->assertSame(StaffingService::AVAILABILITY_AVAILABLE, $result['state']);
        $this->assertSame('Service available', $result['label']);
        $this->assertTrue($result['technical']['technically_ready']);
        $this->assertTrue($result['staffing']['staffed']);
    }

    public function test_technically_ready_but_unstaffed_shows_the_staffing_blocker(): void
    {
        $result = $this->service->availabilityFor($this->asset);

        $this->assertFalse($result['service_available']);
        $this->assertSame(StaffingService::AVAILABILITY_UNSTAFFED, $result['state']);
        $this->assertTrue($result['blocked_by_staffing']);
        $this->assertSame(StaffingService::UNSTAFFED_LABEL, $result['label']);
        $this->assertSame(StaffingService::UNSTAFFED_LABEL, $result['blocker']);
        $this->assertTrue($result['technical']['technically_ready']);
        $this->assertFalse($result['staffing']['staffed']);
    }

    public function test_critical_ticket_blocks_service_even_when_staffed(): void
    {
        $this->staffAsset();
        $this->criticalTicket('Detector failure');

        $result = $this->service->availabilityFor($this->asset);

        $this->assertFalse($result['service_available']);
        $this->assertSame(StaffingService::AVAILABILITY_TECHNICALLY_BLOCKED, $result['state']);
        $this->assertFalse($result['technical']['technically_ready']);
        $this->assertTrue($result['staffing']['staffed']);
        $this->assertSame('Detector failure', $result['blocker']);
    }

    public function test_active_quarantine_blocks_service_even_when_staffed(): void
    {
        $this->staffAsset();
        AssetHold::create([
            'asset_id' => $this->asset->id,
            'type' => 'quarantine',
            'reason' => 'Contamination check',
            'started_at' => now()->subHour(),
            'actor_id' => $this->actor->id,
        ]);

        $result = $this->service->availabilityFor($this->asset);

        $this->assertFalse($result['service_available']);
        $this->assertSame(StaffingService::AVAILABILITY_TECHNICALLY_BLOCKED, $result['state']);
        $this->assertSame('quarantined', $result['technical']['state']);
        $this->assertSame('Contamination check', $result['blocker']);
    }

    public function test_uncommissioned_asset_is_not_available_even_when_staffed(): void
    {
        $installed = $this->asset('X-Ray 02', 'SN-XR-F09-AVAIL-002', 'installed');
        $this->staffAsset();

        $result = $this->service->availabilityFor($installed);

        $this->assertFalse($result['service_available']);
        $this->assertSame(StaffingService::AVAILABILITY_TECHNICALLY_BLOCKED, $result['state']);
        $this->assertSame('not_ready', $result['technical']['state']);
        $this->assertTrue($result['staffing']['staffed']);
    }

    public function test_technical_block_takes_precedence_over_staffing_gap(): void
    {
        $this->criticalTicket('Tube failure');

        $result = $this->service->availabilityFor($this->asset);

        $this->assertFalse($result['service_available']);
        $this->assertSame(StaffingService::AVAILABILITY_TECHNICALLY_BLOCKED, $result['state']);
        $this->assertFalse($result['staffing']['staffed']);
        $this->assertSame('Tube failure', $result['blocker']);
        $this->assertNotSame(StaffingService::UNSTAFFED_LABEL, $result['label']);
    }

    public function test_releasing_the_hold_restores_availability_when_staffed(): void
    {
        $this->staffAsset();
        $hold = AssetHold::create([
            'asset_id' => $this->asset->id,
            'type' => 'out_of_service',
            'reason' => 'Electrical safety review',
            'started_at' => now()->subHour(),
            'actor_id' => $this->actor->id,
        ]);

        $this->assertFalse($this->service->availabilityFor($this->asset)['service_available']);

        $hold->update(['ended_at' => now()]);

        $this->assertTrue($this->service->availabilityFor($this->asset->fresh())['service_available']);
    }

    public function test_required_calibration_checks_block_technical_readiness_when_missing_expired_or_failed(): void
    {
        $category = AssetCategory::create(['name' => 'CT Scanner', 'requires_calibration' => true]);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'CT 01',
            'serial_number' => 'SN-CT-CAL-01',
            'lifecycle_state' => 'commissioned',
        ]);

        // Missing record blocks readiness
        $missing = app(\App\Services\ReadinessService::class)->for($asset->fresh());
        $this->assertFalse($missing['technically_ready']);
        $this->assertSame('not_ready', $missing['state']);
        $this->assertStringContainsString('missing', $missing['blocker']);

        // Expired record blocks readiness
        CalibrationRecord::create([
            'asset_id' => $asset->id,
            'check_type' => 'calibration',
            'checked_at' => now()->subYear(),
            'valid_until' => now()->subDay(),
            'result' => 'pass',
        ]);
        $expired = app(\App\Services\ReadinessService::class)->for($asset->fresh());
        $this->assertFalse($expired['technically_ready']);
        $this->assertStringContainsString('expired', $expired['blocker']);

        // Failed record blocks readiness
        CalibrationRecord::create([
            'asset_id' => $asset->id,
            'check_type' => 'calibration',
            'checked_at' => now()->subHour(),
            'valid_until' => now()->addYear(),
            'result' => 'fail',
        ]);
        $failed = app(\App\Services\ReadinessService::class)->for($asset->fresh());
        $this->assertFalse($failed['technically_ready']);
        $this->assertStringContainsString('failed', $failed['blocker']);

        // Passing, valid record restores technical readiness
        CalibrationRecord::create([
            'asset_id' => $asset->id,
            'check_type' => 'calibration',
            'checked_at' => now(),
            'valid_until' => now()->addYear(),
            'result' => 'pass',
        ]);
        $ready = app(\App\Services\ReadinessService::class)->for($asset->fresh());
        $this->assertTrue($ready['technically_ready']);
        $this->assertNull($ready['calibration_blocker']);
    }

    public function test_failed_safety_record_blocks_even_when_category_does_not_require_calibration(): void
    {
        $this->staffAsset();
        CalibrationRecord::create([
            'asset_id' => $this->asset->id,
            'check_type' => 'safety',
            'checked_at' => now()->subHour(),
            'valid_until' => now()->addYear(),
            'result' => 'fail',
        ]);

        $result = $this->service->availabilityFor($this->asset->fresh());

        $this->assertFalse($result['technical']['technically_ready']);
        $this->assertFalse($result['service_available']);
        $this->assertStringContainsString('Safety check failed', $result['blocker']);
    }

    private function asset(string $name, string $serial, string $lifecycle): Asset
    {
        return Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => $name,
            'serial_number' => $serial,
            'lifecycle_state' => $lifecycle,
        ]);
    }

    private function staffAsset(): User
    {
        $user = User::factory()->create();

        OperatorAuthorization::create([
            'user_id' => $user->id,
            'asset_category_id' => $this->category->id,
            'valid_from' => now()->subDay(),
            'valid_to' => now()->addDay(),
        ]);

        RosterShift::create([
            'user_id' => $user->id,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
        ]);

        return $user;
    }

    private function criticalTicket(string $description): Ticket
    {
        return Ticket::create([
            'asset_id' => $this->asset->id,
            'reported_by' => $this->actor->id,
            'state' => 'reported',
            'severity' => 'critical',
            'description' => $description,
            'occurred_at' => now(),
            'recorded_at' => now(),
        ]);
    }
}
