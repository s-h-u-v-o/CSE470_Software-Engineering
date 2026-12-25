<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\ExpectedEquipment;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\ExpectedEquipmentService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExpectedEquipmentServiceTest extends TestCase
{
    use RefreshDatabase;

    private ExpectedEquipmentService $service;
    private User $admin;
    private AssetCategory $xray;
    private AssetCategory $ultrasound;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ExpectedEquipmentService::class);
        $this->admin = $this->user(Role::ADMINISTRATOR);
        $this->xray = AssetCategory::create(['name' => 'X-Ray', 'description' => 'X-Ray Machines', 'requires_calibration' => true]);
        $this->ultrasound = AssetCategory::create(['name' => 'Ultrasound', 'description' => 'Ultrasound Scanners', 'requires_calibration' => false]);
        $this->actingAs($this->admin);
    }

    public function test_it_reports_missing_expected_equipment(): void
    {
        $this->asset($this->xray, 'X-Ray Machine 01', 'XR-001', 'commissioned');

        $this->service->create($this->admin, [
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray Machine 01',
            'required_quantity' => 3,
        ]);

        $report = $this->service->report();

        $this->assertTrue($report['configured']);
        $this->assertCount(1, $report['missing']);
        $this->assertSame(2, $report['missing'][0]['missing']);
        $this->assertSame(1, $report['missing'][0]['actual_quantity']);
        $this->assertSame(0, $report['summary']['surplus_total']);
        $this->assertSame(2, $report['summary']['missing_total']);
    }

    public function test_it_reports_surplus_and_unlisted_assets_and_ignores_retired_assets(): void
    {
        $this->asset($this->ultrasound, 'Ultrasound Scanner', 'US-001', 'commissioned');
        $this->asset($this->ultrasound, 'Ultrasound Scanner', 'US-002', 'commissioned');
        $this->asset($this->ultrasound, 'Ultrasound Scanner', 'US-RET', 'retired');
        $this->asset($this->ultrasound, 'Unlisted Probe', 'US-003', 'commissioned');

        $this->service->create($this->admin, [
            'asset_category_id' => $this->ultrasound->id,
            'name' => 'Ultrasound Scanner',
            'required_quantity' => 1,
        ]);

        $report = $this->service->report();

        $this->assertCount(1, $report['surplus']);
        $this->assertSame(1, $report['surplus'][0]['surplus']);
        $this->assertSame(2, $report['surplus'][0]['actual_quantity']);
        $this->assertCount(1, $report['unlisted_assets']);
        $this->assertSame('Unlisted Probe', $report['unlisted_assets'][0]->name);
        $this->assertSame(1, $report['summary']['surplus_total']);
        $this->assertSame(1, $report['summary']['unlisted_count']);
    }

    public function test_matching_is_case_insensitive_and_trims_names(): void
    {
        $this->asset($this->xray, '  X-RAY MACHINE 01  ', 'XR-001', 'commissioned');

        $this->service->create($this->admin, [
            'asset_category_id' => $this->xray->id,
            'name' => 'x-ray machine 01',
            'required_quantity' => 1,
        ]);

        $report = $this->service->report();

        $this->assertSame(1, $report['expected'][0]['actual_quantity']);
        $this->assertSame(0, $report['expected'][0]['missing']);
        $this->assertSame(0, $report['expected'][0]['surplus']);
    }

    public function test_only_an_administrator_can_manage_expected_equipment(): void
    {
        $storeKeeper = $this->user(Role::STORE_KEEPER);

        $this->expectException(AuthorizationException::class);

        $this->service->create($storeKeeper, [
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray Machine 01',
            'required_quantity' => 1,
        ]);
    }

    public function test_duplicate_expected_equipment_entry_is_rejected(): void
    {
        $this->service->create($this->admin, [
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray Machine 01',
            'required_quantity' => 1,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->create($this->admin, [
            'asset_category_id' => $this->xray->id,
            'name' => 'x-ray machine 01',
            'required_quantity' => 2,
        ]);
    }

    public function test_admin_can_update_and_delete_expected_equipment(): void
    {
        $entry = $this->service->create($this->admin, [
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray Machine 01',
            'required_quantity' => 1,
        ]);

        $updated = $this->service->update($this->admin, $entry, [
            'required_quantity' => 4,
        ]);

        $this->assertSame(4, $updated->required_quantity);
        $this->assertTrue(ExpectedEquipment::whereKey($entry->id)->exists());

        $this->service->delete($this->admin, $updated);

        $this->assertFalse(ExpectedEquipment::whereKey($entry->id)->exists());
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
        $this->assertTrue(AuditEntry::where('event_type', 'expected_equipment.deleted')->exists());
    }

    public function test_report_page_shows_missing_and_surplus(): void
    {
        $this->asset($this->xray, 'X-Ray Machine 01', 'XR-001', 'commissioned');

        $this->service->create($this->admin, [
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray Machine 01',
            'required_quantity' => 2,
        ]);

        $this->get(route('expected-equipment.index'))
            ->assertOk()
            ->assertSee('Missing Equipment')
            ->assertSee('X-Ray Machine 01');
    }

    public function test_a_forged_administrator_id_cannot_authorize_expected_equipment_changes(): void
    {
        $storeKeeper = $this->user(Role::STORE_KEEPER);
        $this->actingAs($storeKeeper);

        $this->post(route('expected-equipment.store'), [
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray Machine 01',
            'required_quantity' => 1,
            'acting_user_id' => $this->admin->id,
        ])->assertSessionHas('error');

        $this->assertSame(0, ExpectedEquipment::count());
    }

    private function asset(AssetCategory $category, string $name, string $serial, string $state): Asset
    {
        return Asset::create([
            'asset_category_id' => $category->id,
            'name' => $name,
            'serial_number' => $serial,
            'lifecycle_state' => $state,
        ]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}