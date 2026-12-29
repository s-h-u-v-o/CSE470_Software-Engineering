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

    public function test_only_authorized_roles_can_mutate_asset_holds_downtime_and_checklists(): void
    {
        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'Protected equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Protected device',
            'serial_number' => 'PROTECTED-001',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->actingAs($supervisor)
            ->post(route('assets.holds.create', $asset), [
                'type' => 'quarantine',
                'reason' => 'Inspection required',
            ])->assertSessionHas('success');
        $hold = AssetHold::query()->firstOrFail();

        $this->post(route('assets.checklist.add', $asset), [
            'item_name' => 'Electrical safety check',
            'is_mandatory' => '1',
        ])->assertSessionHas('success');
        $checklist = CommissioningChecklist::query()->firstOrFail();

        $this->post(route('assets.downtime.start', $asset), [
            'cause_type' => 'unplanned',
            'reason' => 'Unexpected power fault',
        ])->assertSessionHas('success');
        $startEvent = StatusEvent::query()->where('downtime_action', 'start')->firstOrFail();
        $auditedCount = AuditEntry::query()->count();

        foreach ([Role::AUDITOR, Role::DEPARTMENT_USER, Role::STORE_KEEPER, Role::ADMINISTRATOR] as $role) {
            $actor = User::factory()->create(['role' => $role]);
            $this->actingAs($actor)
                ->get(route('assets.show', $asset))
                ->assertOk()
                ->assertDontSee(route('assets.holds.release', [$asset, $hold]))
                ->assertDontSee(route('assets.holds.create', $asset))
                ->assertDontSee(route('assets.downtime.end', [$asset, $startEvent]))
                ->assertDontSee(route('assets.downtime.start', $asset))
                ->assertDontSee(route('assets.checklist.toggle', [$asset, $checklist]))
                ->assertDontSee(route('assets.checklist.add', $asset));

            $this->post(route('assets.holds.create', $asset), [
                'type' => 'out_of_service',
                'reason' => 'Unauthorized attempt',
            ])->assertForbidden();
            $this->post(route('assets.holds.release', [$asset, $hold]))->assertForbidden();
            $this->post(route('assets.downtime.start', $asset), [
                'cause_type' => 'unplanned',
                'reason' => 'Unauthorized attempt',
            ])->assertForbidden();
            $this->post(route('assets.downtime.end', [$asset, $startEvent]))->assertForbidden();
            $this->post(route('assets.checklist.add', $asset), [
                'item_name' => 'Unauthorized item',
            ])->assertForbidden();
            $this->post(route('assets.checklist.toggle', [$asset, $checklist]))->assertForbidden();
        }

        $engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $this->actingAs($engineer)
            ->get(route('assets.show', $asset))
            ->assertOk()
            ->assertDontSee(route('assets.holds.release', [$asset, $hold]))
            ->assertDontSee(route('assets.holds.create', $asset))
            ->assertSee(route('assets.downtime.start', $asset))
            ->assertSee(route('assets.checklist.add', $asset));

        $this->post(route('assets.holds.create', $asset), [
            'type' => 'out_of_service',
            'reason' => 'Engineer cannot authorize a hold',
        ])->assertForbidden();
        $this->post(route('assets.holds.release', [$asset, $hold]))->assertForbidden();

        $this->assertSame($auditedCount, AuditEntry::query()->count());
        $this->assertSame(1, AssetHold::query()->count());
        $this->assertNull($hold->fresh()->ended_at);
        $this->assertSame(1, CommissioningChecklist::query()->count());
        $this->assertFalse((bool) $checklist->fresh()->is_passed);
        $this->assertSame(1, StatusEvent::query()->where('downtime_action', 'start')->count());
        $this->assertSame(0, StatusEvent::query()->where('downtime_action', 'end')->count());
    }
}
