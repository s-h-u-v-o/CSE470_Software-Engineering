<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F09 through HTTP: the readiness dashboard reports the three measures separately. */
class ReadinessDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));
        $this->withoutMiddleware(\Illuminate\Auth\Middleware\Authenticate::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dashboard_shows_technical_staffing_and_service_availability(): void
    {
        $reporter = User::factory()->create();

        $unstaffedCategory = AssetCategory::create(['name' => 'X-Ray']);
        Asset::create([
            'asset_category_id' => $unstaffedCategory->id,
            'name' => 'Unstaffed X-Ray',
            'serial_number' => 'SN-XR-DASH-001',
            'lifecycle_state' => 'commissioned',
        ]);

        $staffedCategory = AssetCategory::create(['name' => 'Ultrasound']);
        Asset::create([
            'asset_category_id' => $staffedCategory->id,
            'name' => 'Staffed Ultrasound',
            'serial_number' => 'SN-US-DASH-002',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->staff($staffedCategory);

        $blockedCategory = AssetCategory::create(['name' => 'ECG']);
        $blockedAsset = Asset::create([
            'asset_category_id' => $blockedCategory->id,
            'name' => 'Blocked ECG',
            'serial_number' => 'SN-ECG-DASH-003',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->staff($blockedCategory);
        Ticket::create([
            'asset_id' => $blockedAsset->id,
            'reported_by' => $reporter->id,
            'state' => 'reported',
            'severity' => 'critical',
            'description' => 'Lead wire failure',
            'occurred_at' => now(),
            'recorded_at' => now(),
        ]);

        $response = $this->get(route('readiness.dashboard'));

        $response->assertOk()
            ->assertSee('Service Readiness')
            ->assertSee('Unstaffed X-Ray')
            ->assertSee('Staffed Ultrasound')
            ->assertSee('Blocked ECG')
            ->assertSeeText('No qualified operator rostered')
            ->assertSeeText('Blocked by ticket')
            ->assertSeeText('Lead wire failure')
            ->assertSeeText('Staffing blocker only. Equipment is technically fit.');
    }

    private function staff(AssetCategory $category): User
    {
        $user = User::factory()->create();

        OperatorAuthorization::create([
            'user_id' => $user->id,
            'asset_category_id' => $category->id,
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
}
