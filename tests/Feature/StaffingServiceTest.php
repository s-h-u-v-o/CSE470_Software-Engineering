<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\User;
use App\Services\StaffingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F09: staffing readiness is derived from valid authorizations and roster shifts. */
class StaffingServiceTest extends TestCase
{
    use RefreshDatabase;

    private StaffingService $service;

    private AssetCategory $category;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $this->service = app(StaffingService::class);
        $this->category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-XR-F09-001',
            'lifecycle_state' => 'commissioned',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_asset_is_unstaffed_without_authorized_operator(): void
    {
        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_NO_AUTHORIZATION, $status['state']);
        $this->assertSame(StaffingService::UNSTAFFED_LABEL, $status['blocker']);
        $this->assertFalse($this->service->isStaffed($this->asset));
    }

    public function test_asset_is_staffed_with_valid_authorization_and_shift(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->subDay(), now()->addDay());
        $this->shift($user, now()->subHour(), now()->addHour());

        $status = $this->service->statusFor($this->asset);

        $this->assertTrue($status['staffed']);
        $this->assertSame(StaffingService::STATE_STAFFED, $status['state']);
        $this->assertNull($status['blocker']);
        $this->assertCount(1, $status['authorized_operators']);
        $this->assertCount(1, $status['rostered_operators']);
        $this->assertTrue($this->service->isStaffed($this->asset));
    }

    public function test_asset_is_unstaffed_if_authorized_but_not_rostered(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->subDay(), now()->addDay());

        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_NO_ROSTER_SHIFT, $status['state']);
        $this->assertCount(1, $status['authorized_operators']);
        $this->assertCount(0, $status['rostered_operators']);
    }

    public function test_expired_authorization_does_not_count(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->subDays(10), now()->subDay());
        $this->shift($user, now()->subHour(), now()->addHour());

        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_AUTHORIZATION_INACTIVE, $status['state']);
    }

    public function test_future_authorization_does_not_count(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->addDay(), now()->addDays(10));
        $this->shift($user, now()->subHour(), now()->addHour());

        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_AUTHORIZATION_INACTIVE, $status['state']);
    }

    public function test_authorization_for_another_category_does_not_count(): void
    {
        $otherCategory = AssetCategory::create(['name' => 'Ultrasound']);
        $user = $this->user();
        $this->authorize($user, now()->subDay(), now()->addDay(), $otherCategory);
        $this->shift($user, now()->subHour(), now()->addHour());

        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_NO_AUTHORIZATION, $status['state']);
    }

    public function test_shift_outside_the_evaluation_time_does_not_count(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->subDay(), now()->addDay());
        $this->shift($user, now()->addDay(), now()->addDays(2));

        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_NO_ROSTER_SHIFT, $status['state']);
    }

    public function test_only_one_qualified_operator_needs_to_be_rostered(): void
    {
        $rostered = $this->user();
        $offDuty = $this->user();

        $this->authorize($rostered, now()->subDay(), now()->addDay());
        $this->authorize($offDuty, now()->subDay(), now()->addDay());
        $this->shift($rostered, now()->subHour(), now()->addHour());

        $status = $this->service->statusFor($this->asset);

        $this->assertTrue($status['staffed']);
        $this->assertCount(2, $status['authorized_operators']);
        $this->assertCount(1, $status['rostered_operators']);
    }

    public function test_shift_start_boundary_is_covered(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->subDay(), now()->addDay());
        $this->shift($user, now(), now()->addHour());

        $this->assertTrue($this->service->statusFor($this->asset)['staffed']);
    }

    public function test_shift_end_boundary_is_not_covered(): void
    {
        $user = $this->user();
        $this->authorize($user, now()->subDay(), now()->addDay());
        $this->shift($user, now()->subHour(), now());

        $status = $this->service->statusFor($this->asset);

        $this->assertFalse($status['staffed']);
        $this->assertSame(StaffingService::STATE_NO_ROSTER_SHIFT, $status['state']);
    }

    public function test_historical_evaluation_uses_the_records_valid_at_that_time(): void
    {
        $user = $this->user();
        $this->authorize($user, Carbon::parse('2026-12-12 09:00:00'), Carbon::parse('2026-12-12 11:00:00'));
        $this->shift($user, Carbon::parse('2026-12-12 09:00:00'), Carbon::parse('2026-12-12 11:00:00'));

        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00'));

        $historical = $this->service->statusFor($this->asset, Carbon::parse('2026-12-12 10:00:00'));
        $current = $this->service->statusFor($this->asset);

        $this->assertTrue($historical['staffed']);
        $this->assertFalse($current['staffed']);
        $this->assertSame(StaffingService::STATE_AUTHORIZATION_INACTIVE, $current['state']);
    }

    private function user(): User
    {
        return User::factory()->create();
    }

    private function authorize(
        User $user,
        Carbon $from,
        Carbon $to,
        ?AssetCategory $category = null
    ): OperatorAuthorization {
        return OperatorAuthorization::create([
            'user_id' => $user->id,
            'asset_category_id' => ($category ?? $this->category)->id,
            'valid_from' => $from,
            'valid_to' => $to,
        ]);
    }

    private function shift(User $user, Carbon $start, Carbon $end): RosterShift
    {
        return RosterShift::create([
            'user_id' => $user->id,
            'start_time' => $start,
            'end_time' => $end,
        ]);
    }
}
