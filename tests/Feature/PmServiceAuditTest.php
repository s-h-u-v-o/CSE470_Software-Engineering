<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PmServiceAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_pm_plan_creation_versioning_and_completion_are_audited(): void
    {
        $actor = User::factory()->create(['role' => Role::ENGINEER]);
        $category = AssetCategory::create(['name' => 'PM audit equipment']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'PM audit device',
            'serial_number' => 'PM-AUDIT-001',
            'lifecycle_state' => 'commissioned',
        ]);
        $service = app(PmService::class);

        $plan = $service->createPlan(
            asset: $asset,
            category: null,
            name: 'Audited preventive maintenance',
            intervalDays: 30,
            effectiveFrom: now(),
            createdBy: (int) $actor->getKey(),
            actor: $actor,
        );
        $version = $service->addVersion(
            plan: $plan,
            intervalDays: 45,
            effectiveFrom: now()->addDay(),
            createdBy: (int) $actor->getKey(),
            notes: 'Updated interval',
            actor: $actor,
        );
        $service->complete($plan, now()->addDays(2), $actor);

        $this->assertSame([
            'pm.plan_created',
            'pm.plan_version_added',
            'pm.plan_completed',
        ], AuditEntry::query()->orderBy('sequence')->pluck('event_type')->all());
        $this->assertSame($actor->id, AuditEntry::query()->firstOrFail()->actor_id);
        $this->assertSame((int) $version->getKey(), AuditEntry::query()
            ->where('event_type', 'pm.plan_version_added')
            ->firstOrFail()
            ->payload['version_id']);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }
}
