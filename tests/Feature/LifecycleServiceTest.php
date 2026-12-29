<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Ticket;
use App\Models\User;
use App\Services\LifecycleService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_transition_succeeds_and_records_history()
    {
        $user = User::factory()->create(['role' => Role::STORE_KEEPER]);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-123',
            'lifecycle_state' => 'received_crated'
        ]);

        $service = app(LifecycleService::class);
        $service->transition($asset, 'installed', $user->id);

        $this->assertEquals('installed', $asset->fresh()->lifecycle_state);
        
        $this->assertDatabaseHas('status_events', [
            'asset_id' => $asset->id,
            'previous_state' => 'received_crated',
            'next_state' => 'installed'
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'event_type' => 'asset.lifecycle_transition',
            'actor_id' => $user->id,
            'subject_id' => $asset->id,
        ]);
    }

    public function test_invalid_transition_is_rejected()
    {
        $user = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-123',
            'lifecycle_state' => 'received_crated'
        ]);

        $service = app(LifecycleService::class);
        
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Invalid lifecycle transition from 'received_crated' to 'commissioned'.");
        
        // Try to skip 'installed' and go straight to 'commissioned'
        $service->transition($asset, 'commissioned', $user->id);
    }
    public function test_asset_cannot_be_commissioned_without_a_checklist()
    {
        $user = User::factory()->create(['role' => Role::ENGINEER]);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-123',
            'lifecycle_state' => 'installed' 
        ]);

        $service = app(LifecycleService::class);
        
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Cannot commission asset: No mandatory checklist items found.");
        
        $service->transition($asset, 'commissioned', $user->id);
    }

    public function test_asset_can_be_commissioned_when_all_mandatory_items_pass()
    {
        $user = User::factory()->create(['role' => Role::ENGINEER]);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-123',
            'lifecycle_state' => 'installed' 
        ]);

        // Add a passing checklist item
        $asset->commissioningChecklists()->create([
            'item_name' => 'Electrical Safety',
            'is_mandatory' => true,
            'is_passed' => true,
            'checked_by' => $user->id
        ]);

        $service = app(LifecycleService::class);
        $service->transition($asset, 'commissioned', $user->id);

        $this->assertEquals('commissioned', $asset->fresh()->lifecycle_state);
    }

    public function test_department_user_cannot_install_asset(): void
    {
        $user = User::factory()->create(['role' => Role::DEPARTMENT_USER]);
        $category = AssetCategory::create(['name' => 'Restricted equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Restricted device',
            'serial_number' => 'RESTRICTED-001',
            'lifecycle_state' => 'received_crated',
        ]);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(LifecycleService::class)->transition($asset, 'installed', $user->id);
    }

    public function test_retirement_requires_a_decision_reason(): void
    {
        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'Retirement reason equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Retirement reason device',
            'serial_number' => 'RETIRE-REASON-001',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->expectExceptionMessage('A decision reason is required to retire an asset.');
        app(LifecycleService::class)->transition($asset, 'retired', $supervisor->id);
    }

    public function test_engineer_cannot_retire_asset(): void
    {
        $engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $category = AssetCategory::create(['name' => 'Engineer retirement equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Engineer retirement device',
            'serial_number' => 'RETIRE-ENGINEER-001',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(LifecycleService::class)->transition($asset, 'retired', $engineer->id, 'Retirement requested');
    }

    public function test_retirement_is_blocked_while_open_tickets_remain(): void
    {
        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $reporter = User::factory()->create(['role' => Role::DEPARTMENT_USER]);
        $category = AssetCategory::create(['name' => 'Open ticket equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Open ticket device',
            'serial_number' => 'RETIRE-TICKET-001',
            'lifecycle_state' => 'commissioned',
        ]);
        Ticket::create([
            'asset_id' => $asset->id,
            'reported_by' => $reporter->id,
            'description' => 'Unresolved fault',
        ]);

        $this->expectExceptionMessage('Cannot retire an asset while open tickets remain.');
        app(LifecycleService::class)->transition($asset, 'retired', $supervisor->id, 'Asset replacement approved');
    }

    public function test_supervisor_can_retire_without_open_tickets_and_reason_is_audited(): void
    {
        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'Retirable equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Retirable device',
            'serial_number' => 'RETIRE-OK-001',
            'lifecycle_state' => 'commissioned',
        ]);

        app(LifecycleService::class)->transition($asset, 'retired', $supervisor->id, 'Replaced by newer equipment');

        $this->assertSame('retired', $asset->fresh()->lifecycle_state);
        $this->assertDatabaseHas('status_events', [
            'asset_id' => $asset->id,
            'next_state' => 'retired',
            'reason' => 'Replaced by newer equipment',
        ]);
        $this->assertDatabaseHas('audit_entries', [
            'event_type' => 'asset.lifecycle_transition',
            'actor_id' => $supervisor->id,
            'subject_id' => $asset->id,
            'payload->reason' => 'Replaced by newer equipment',
        ]);
    }

    public function test_unauthorized_lifecycle_post_returns_forbidden(): void
    {
        $user = User::factory()->create(['role' => Role::AUDITOR]);
        $category = AssetCategory::create(['name' => 'Read only equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Read only device',
            'serial_number' => 'READONLY-001',
            'lifecycle_state' => 'received_crated',
        ]);

        $this->actingAs($user)
            ->post(route('assets.transition', $asset), ['state' => 'installed'])
            ->assertForbidden();
    }

    public function test_retirement_reason_is_required_by_the_http_endpoint(): void
    {
        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'HTTP retirement equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'HTTP retirement device',
            'serial_number' => 'RETIRE-HTTP-001',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->actingAs($supervisor)
            ->post(route('assets.transition', $asset), ['state' => 'retired'])
            ->assertSessionHasErrors('reason');

        $this->assertSame('commissioned', $asset->fresh()->lifecycle_state);
    }

    public function test_lifecycle_controls_are_only_shown_to_roles_allowed_for_each_transition(): void
    {
        $category = AssetCategory::create(['name' => 'Lifecycle controls equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Lifecycle controls device',
            'serial_number' => 'LIFECYCLE-CONTROLS-001',
            'lifecycle_state' => 'received_crated',
        ]);
        $transitionUrl = route('assets.transition', $asset);

        $auditor = User::factory()->create(['role' => Role::AUDITOR]);
        $this->actingAs($auditor)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertDontSee($transitionUrl);

        $storeKeeper = User::factory()->create(['role' => Role::STORE_KEEPER]);
        $this->actingAs($storeKeeper)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertSee($transitionUrl);

        $asset->update(['lifecycle_state' => 'installed']);
        $this->actingAs($storeKeeper)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertDontSee($transitionUrl);

        $engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $this->actingAs($engineer)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertSee($transitionUrl);

        $asset->update(['lifecycle_state' => 'commissioned']);
        $this->actingAs($engineer)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertDontSee($transitionUrl);

        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $this->actingAs($supervisor)
            ->get(route('assets.index'))
            ->assertOk()
            ->assertSee($transitionUrl)
            ->assertSee('name="reason"', false);
    }
}