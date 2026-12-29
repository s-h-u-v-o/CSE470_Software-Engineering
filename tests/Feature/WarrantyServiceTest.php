<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\WarrantyTerm;
use App\Services\WarrantyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WarrantyServiceTest extends TestCase
{
    use RefreshDatabase;

    private function createAsset($state = 'commissioned', $serial = 'SN-123') {
        $category = AssetCategory::create(['name' => 'X-Ray']);
        return Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray Machine',
            'serial_number' => $serial,
            'lifecycle_state' => $state
        ]);
    }

    public function test_it_finds_expiring_warranties()
    {
        $asset = $this->createAsset();
        
        // Expiring in 15 days (should be caught)
        WarrantyTerm::create([
            'asset_id' => $asset->id,
            'provider_name' => 'GE',
            'term_type' => 'warranty',
            'start_date' => now()->subYear(),
            'end_date' => now()->addDays(15),
        ]);

        // Expiring in 60 days (should NOT be caught)
        WarrantyTerm::create([
            'asset_id' => $asset->id,
            'provider_name' => 'Siemens',
            'term_type' => 'amc',
            'start_date' => now(),
            'end_date' => now()->addDays(60),
        ]);

        $service = new WarrantyService();
        $expiring = $service->getExpiringTerms(30);

        $this->assertCount(1, $expiring);
        $this->assertEquals('GE', $expiring->first()->provider_name);
    }

    public function test_gap_rule_g2_flags_warranty_on_uncommissioned_asset()
    {
        // Asset is still in the crate
        $asset = $this->createAsset('received_crated');
        
        WarrantyTerm::create([
            'asset_id' => $asset->id,
            'provider_name' => 'GE',
            'term_type' => 'warranty',
            'start_date' => now(),
            'end_date' => now()->addMonths(6),
        ]);

        $service = new WarrantyService();
        $gaps = $service->getWarrantyOnUncommissionedAssets();

        $this->assertCount(1, $gaps);
        $this->assertEquals('received_crated', $gaps->first()->asset->lifecycle_state);
    }

    public function test_gap_rule_g2_ignores_warranty_on_commissioned_asset()
    {
        // Asset is commissioned (working normally)
        $asset = $this->createAsset('commissioned');
        
        WarrantyTerm::create([
            'asset_id' => $asset->id,
            'provider_name' => 'GE',
            'term_type' => 'warranty',
            'start_date' => now(),
            'end_date' => now()->addMonths(6),
        ]);

        $service = new WarrantyService();
        $gaps = $service->getWarrantyOnUncommissionedAssets();

        $this->assertCount(0, $gaps);
    }

    public function test_warranty_tracker_page_shows_expiring_uncommissioned_and_allows_creation()
    {
        $admin = \App\Models\User::factory()->create(['role' => \App\Support\Role::ADMINISTRATOR]);
        $deptUser = \App\Models\User::factory()->create(['role' => \App\Support\Role::DEPARTMENT_USER]);
        $asset = $this->createAsset('received_crated', 'SN-WAR-HTTP-1');

        WarrantyTerm::create([
            'asset_id' => $asset->id,
            'provider_name' => 'Philips',
            'term_type' => 'warranty',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->actingAs($deptUser)
            ->get(route('warranties.index', ['days' => 15]))
            ->assertOk()
            ->assertSee('Warranty & AMC Tracker')
            ->assertSee('Philips')
            ->assertSee('Active coverage on uncommissioned assets');

        $this->actingAs($deptUser)
            ->post(route('warranties.store'), [
                'asset_id' => $asset->id,
                'provider_name' => 'Unauthorized',
                'term_type' => 'amc',
                'start_date' => now()->toDateString(),
                'end_date' => now()->addYear()->toDateString(),
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('warranties.store'), [
                'asset_id' => $asset->id,
                'provider_name' => 'Siemens',
                'term_type' => 'amc',
                'start_date' => now()->toDateString(),
                'end_date' => now()->addYear()->toDateString(),
            ])
            ->assertRedirect(route('warranties.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('warranty_terms', [
            'asset_id' => $asset->id,
            'provider_name' => 'Siemens',
            'term_type' => 'amc',
        ]);
    }
}