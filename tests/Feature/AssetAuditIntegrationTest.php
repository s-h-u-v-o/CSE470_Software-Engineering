<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetHold;
use App\Models\AuditEntry;
use App\Models\CommissioningChecklist;
use App\Models\StatusEvent;
use App\Models\User;
use App\Services\AuditChainService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssetAuditIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_asset_holds_checklist_and_downtime_writes_are_audited(): void
    {
        $actor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'Audit equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Audit device',
            'serial_number' => 'AUDIT-001',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->actingAs($actor);

        $this->post(route('assets.holds.create', $asset), [
            'type' => 'quarantine',
            'reason' => 'Inspection required',
        ])->assertSessionHas('success');
        $hold = AssetHold::query()->firstOrFail();
        $this->post(route('assets.holds.release', [$asset, $hold]))
            ->assertSessionHas('success');

        $this->post(route('assets.checklist.add', $asset), [
            'item_name' => 'Electrical safety check',
            'is_mandatory' => '1',
        ])->assertSessionHas('success');
        $checklist = CommissioningChecklist::query()->firstOrFail();
        $this->post(route('assets.checklist.toggle', [$asset, $checklist]))
            ->assertSessionHas('success');

        $this->post(route('assets.downtime.start', $asset), [
            'cause_type' => 'unplanned',
            'reason' => 'Unexpected power fault',
        ])->assertSessionHas('success');
        $startEvent = StatusEvent::query()->where('downtime_action', 'start')->firstOrFail();
        $this->post(route('assets.downtime.end', [$asset, $startEvent]))
            ->assertSessionHas('success');

        $this->assertSame(6, AuditEntry::query()->count());
        foreach ([
            'asset.hold_activated',
            'asset.hold_released',
            'asset.checklist_item_added',
            'asset.checklist_item_toggled',
            'asset.downtime_started',
            'asset.downtime_ended',
        ] as $eventType) {
            $this->assertDatabaseHas('audit_entries', [
                'event_type' => $eventType,
                'actor_id' => $actor->id,
            ]);
        }
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }
}
