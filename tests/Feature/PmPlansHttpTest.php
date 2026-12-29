<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * F12 HTTP surface: the pm.plans page and its write actions.
 */
class PmPlansHttpTest extends TestCase
{
    use RefreshDatabase;

    private AssetCategory $category;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $this->actingAs(User::factory()->create(['role' => Role::ENGINEER]));

        $this->category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-XR-F12-HTTP',
            'lifecycle_state' => 'commissioned',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_pm_plans_page_loads_and_shows_a_plan(): void
    {
        $this->createPlan();

        $response = $this->get(route('pm.plans'));

        $response->assertOk();
        $response->assertSee('Preventive Maintenance Plans');
        $response->assertSee('HTTP PM');
        $response->assertSee('X-Ray 01');
    }

    public function test_the_page_shows_an_overdue_plan(): void
    {
        $this->createPlan(10, Carbon::parse('2026-01-01 00:00:00'));

        $this->get(route('pm.plans'))->assertOk()->assertSee('Overdue');
    }

    public function test_a_plan_can_be_created_through_http(): void
    {
        $response = $this->post(route('pm.plans.store'), [
            'name' => 'New PM',
            'target' => 'asset:'.$this->asset->id,
            'interval_days' => 30,
            'duration_minutes' => 120,
            'criticality_weight' => 5,
            'effective_from' => '2026-01-01 00:00:00',
            'last_completed_at' => '2026-01-01 00:00:00',
            'notes' => 'Created in a test.',
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('pm_plans', [
            'name' => 'New PM',
            'asset_id' => $this->asset->id,
            'duration_minutes' => 120,
            'criticality_weight' => 5,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('pm_plan_versions', [
            'interval_days' => 30,
            'version_number' => 1,
        ]);

        $plan = PmPlan::query()->where('name', 'New PM')->firstOrFail();
        $this->assertSame('2026-01-31 00:00:00', $plan->next_due_at->toDateTimeString());
    }

    public function test_an_invalid_interval_is_rejected(): void
    {
        $response = $this->from(route('pm.plans'))->post(route('pm.plans.store'), [
            'name' => 'Bad PM',
            'target' => 'asset:'.$this->asset->id,
            'interval_days' => 0,
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHasErrors('interval_days');
        $this->assertDatabaseCount('pm_plans', 0);
    }

    public function test_an_unknown_target_is_rejected(): void
    {
        $response = $this->from(route('pm.plans'))->post(route('pm.plans.store'), [
            'name' => 'Missing target',
            'target' => 'category:999999',
            'interval_days' => 30,
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('pm_plans', 0);
    }

    public function test_adding_a_version_keeps_the_existing_due_date(): void
    {
        $plan = $this->createPlan(30, Carbon::parse('2026-01-01 00:00:00'));
        $originalDue = $plan->next_due_at->toDateTimeString();

        $response = $this->from(route('pm.plans'))->post(
            route('pm.plans.versions.store', $plan),
            [
                'interval_days' => 60,
                'effective_from' => '2026-01-15 00:00:00',
                'notes' => 'Interval changed.',
            ]
        );

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('success');

        $plan->refresh();
        $this->assertSame($originalDue, $plan->next_due_at->toDateTimeString());
        $this->assertSame(2, $plan->versions()->count());
    }

    public function test_completing_a_pm_advances_the_due_date(): void
    {
        $plan = $this->createPlan(30, Carbon::parse('2026-01-01 00:00:00'));

        $response = $this->from(route('pm.plans'))->post(
            route('pm.plans.complete', $plan),
            ['completed_at' => '2026-02-10 00:00:00']
        );

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('success');

        $plan->refresh();
        $this->assertSame('2026-02-10 00:00:00', $plan->last_completed_at->toDateTimeString());
        $this->assertSame('2026-03-12 00:00:00', $plan->next_due_at->toDateTimeString());
    }

    public function test_the_page_shows_an_empty_state_without_plans(): void
    {
        $this->get(route('pm.plans'))
            ->assertOk()
            ->assertSee('No PM plans yet');
    }

    public function test_unauthorized_roles_cannot_create_version_or_complete_pm_plans(): void
    {
        $plan = $this->createPlan(30, Carbon::parse('2026-01-01 00:00:00'));

        foreach ([Role::DEPARTMENT_USER, Role::STORE_KEEPER, Role::AUDITOR] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)
                ->post(route('pm.plans.store'), [
                    'name' => 'Unauthorized PM',
                    'target' => 'asset:'.$this->asset->id,
                    'interval_days' => 30,
                ])
                ->assertForbidden();

            $this->actingAs($user)
                ->post(route('pm.plans.versions.store', $plan), [
                    'interval_days' => 60,
                ])
                ->assertForbidden();

            $this->actingAs($user)
                ->post(route('pm.plans.complete', $plan), [])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('pm_plans', 1);
        $this->assertSame(1, $plan->versions()->count());
        $this->assertSame('2026-01-01 00:00:00', $plan->fresh()->last_completed_at->toDateTimeString());
    }

    private function createPlan(int $interval = 30, ?Carbon $lastCompleted = null): PmPlan
    {
        return app(PmService::class)->createPlan(
            $this->asset,
            null,
            'HTTP PM',
            $interval,
            Carbon::parse('2026-01-01 00:00:00'),
            $lastCompleted,
        );
    }
}
