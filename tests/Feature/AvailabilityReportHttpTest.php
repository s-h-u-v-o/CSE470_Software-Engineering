<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\StatusEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AvailabilityReportHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-09 18:00:00'));

        $this->actor = User::factory()->create();
        $category = AssetCategory::create(['name' => 'F11 HTTP Category']);
        $this->withoutMiddleware(\Illuminate\Auth\Middleware\Authenticate::class);
        $this->asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'F11 HTTP Asset',
            'serial_number' => 'F11-HTTP-001',
            'lifecycle_state' => 'commissioned',
        ]);

        StatusEvent::create([
            'asset_id' => $this->asset->id,
            'previous_state' => 'installed',
            'next_state' => 'commissioned',
            'occurred_at' => Carbon::parse('2026-10-01 00:00:00'),
            'recorded_at' => Carbon::parse('2026-10-01 00:00:00'),
            'actor_id' => $this->actor->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_availability_report_page_loads(): void
    {
        $response = $this->get(route('reports.availability'));

        $response->assertOk();
        $response->assertSee('Availability Report');
        $response->assertSee('F11 HTTP Asset');
        $response->assertSee('Scheduled time');
    }

    public function test_availability_report_accepts_an_explicit_window(): void
    {
        $url = '/reports/availability?'.http_build_query([
            'from' => '2026-11-09 00:00:00',
            'to' => '2026-11-09 18:00:00',
        ]);

        $response = $this->get($url);

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(600, $rows->first()['scheduled_minutes']);
        $this->assertSame(600, $rows->first()['staffing_unavailable_minutes']);
    }

    public function test_availability_report_rejects_an_inverted_window(): void
    {
        $url = '/reports/availability?'.http_build_query([
            'from' => '2026-11-09 18:00:00',
            'to' => '2026-11-09 08:00:00',
        ]);

        $response = $this->get($url);

        $response->assertRedirect(route('reports.availability'));
        $response->assertSessionHas('error', 'The report end must be after its start.');
    }

    public function test_availability_report_rejects_an_invalid_date(): void
    {
        $response = $this->get('/reports/availability?from=not-a-date');

        $response->assertRedirect(route('reports.availability'));
        $response->assertSessionHas('error');
    }

    public function test_availability_report_shows_an_empty_state_without_assets(): void
    {
        Asset::query()->delete();

        $response = $this->get(route('reports.availability'));

        $response->assertOk();
        $response->assertSee('No assets found');
        $response->assertSee('N/A');
        $response->assertDontSee('0.00%');
    }
}
