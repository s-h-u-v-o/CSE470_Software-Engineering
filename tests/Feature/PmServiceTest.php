<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\PmPlan;
use App\Services\PmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * F12: PM plans, immutable interval versions and the due engine.
 */
class PmServiceTest extends TestCase
{
    use RefreshDatabase;

    private PmService $service;

    private AssetCategory $category;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $this->service = app(PmService::class);
        $this->category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-XR-F12-001',
            'lifecycle_state' => 'commissioned',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_due_date_is_last_completion_plus_interval(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
            Carbon::parse('2026-02-01 00:00:00'),
        );

        $this->assertSame('2026-02-01 00:00:00', $plan->last_completed_at->toDateTimeString());
        $this->assertSame('2026-03-03 00:00:00', $plan->next_due_at->toDateTimeString());
        $this->assertSame(1, $plan->dueVersion->version_number);
    }

    public function test_first_due_date_is_anchored_to_plan_effective_time_without_a_completion(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            14,
            Carbon::parse('2026-01-01 08:00:00'),
        );

        $this->assertNull($plan->last_completed_at);
        $this->assertSame('2026-01-15 08:00:00', $plan->next_due_at->toDateTimeString());
    }

    public function test_adding_an_interval_version_does_not_rewrite_the_existing_due_date(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
            Carbon::parse('2026-01-01 00:00:00'),
        );

        $this->assertSame('2026-01-31 00:00:00', $plan->next_due_at->toDateTimeString());

        $this->service->addVersion($plan, 60, Carbon::parse('2026-01-15 00:00:00'));

        $plan->refresh();

        $this->assertSame('2026-01-31 00:00:00', $plan->next_due_at->toDateTimeString());
        $this->assertSame(1, $plan->dueVersion->version_number);
        $this->assertSame(2, $plan->versions()->count());
    }

    public function test_a_later_completion_uses_the_version_effective_at_completion_time(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
            Carbon::parse('2026-01-01 00:00:00'),
        );

        $this->service->addVersion($plan, 60, Carbon::parse('2026-02-01 00:00:00'));

        $plan = $this->service->complete($plan, Carbon::parse('2026-02-10 00:00:00'));

        $this->assertSame('2026-04-11 00:00:00', $plan->next_due_at->toDateTimeString());
        $this->assertSame(2, $plan->dueVersion->version_number);
    }

    public function test_a_backdated_completion_uses_the_version_that_was_effective_then(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
            Carbon::parse('2026-01-01 00:00:00'),
        );

        $this->service->addVersion($plan, 60, Carbon::parse('2026-02-01 00:00:00'));

        // Backdated before the second version took effect, so the 30-day
        // interval still applies and the past due date is not rewritten.
        $plan = $this->service->complete($plan, Carbon::parse('2026-01-10 00:00:00'));

        $this->assertSame('2026-02-09 00:00:00', $plan->next_due_at->toDateTimeString());
        $this->assertSame(1, $plan->dueVersion->version_number);
    }

    public function test_completions_advance_the_due_date_from_the_actual_completion(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
            Carbon::parse('2026-01-01 00:00:00'),
        );

        // Complete late, after the previous due date of 2026-01-31.
        $plan = $this->service->complete($plan, Carbon::parse('2026-02-20 00:00:00'));

        $this->assertSame('2026-02-20 00:00:00', $plan->last_completed_at->toDateTimeString());
        $this->assertSame('2026-03-22 00:00:00', $plan->next_due_at->toDateTimeString());
    }

    public function test_version_numbers_increment_and_old_versions_stay_unchanged(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
        );

        $v1 = $plan->versions()->first();
        $v2 = $this->service->addVersion($plan, 60, Carbon::parse('2026-01-15 00:00:00'));
        $v3 = $this->service->addVersion($plan, 90, Carbon::parse('2026-02-15 00:00:00'));

        $v1->refresh();

        $this->assertSame(1, $v1->version_number);
        $this->assertSame(30, $v1->interval_days);
        $this->assertSame(2, $v2->version_number);
        $this->assertSame(3, $v3->version_number);
        $this->assertSame(3, $plan->versions()->count());
    }

    public function test_a_new_version_must_take_effect_after_the_latest_version(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-01-01 00:00:00'),
        );

        $this->expectException(InvalidArgumentException::class);

        $this->service->addVersion($plan, 60, Carbon::parse('2026-01-01 00:00:00'));
    }

    public function test_interval_must_be_at_least_one_day(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->createPlan($this->asset, null, 'X-Ray PM', 0);
    }

    public function test_plan_requires_a_target(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->createPlan(null, null, 'Orphan PM', 30);
    }

    public function test_plan_cannot_target_an_asset_and_a_category_together(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->createPlan($this->asset, $this->category, 'Double PM', 30);
    }

    public function test_completion_before_the_first_version_is_rejected(): void
    {
        $plan = $this->service->createPlan(
            $this->asset,
            null,
            'X-Ray PM',
            30,
            Carbon::parse('2026-02-01 00:00:00'),
        );

        $this->expectException(InvalidArgumentException::class);

        $this->service->complete($plan, Carbon::parse('2026-01-01 00:00:00'));
    }

    public function test_overdue_scope_returns_only_active_past_due_plans(): void
    {
        $past = $this->service->createPlan(
            $this->asset, null, 'Past due', 10,
            Carbon::parse('2026-01-01 00:00:00'), Carbon::parse('2026-01-01 00:00:00'),
        );

        $future = $this->service->createPlan(
            $this->asset, null, 'Future', 30, now(), now(),
        );

        $inactive = $this->service->createPlan(
            $this->asset, null, 'Inactive', 10,
            Carbon::parse('2026-01-01 00:00:00'), Carbon::parse('2026-01-01 00:00:00'),
        );
        $inactive->update(['is_active' => false]);

        $overdueIds = PmPlan::query()->overdue()->pluck('id');

        $this->assertTrue($overdueIds->contains($past->id));
        $this->assertFalse($overdueIds->contains($future->id));
        $this->assertFalse($overdueIds->contains($inactive->id));
    }

    public function test_status_classifies_overdue_due_soon_scheduled_and_no_due_date(): void
    {
        $overdue = $this->service->createPlan(
            $this->asset, null, 'Overdue', 10,
            Carbon::parse('2026-11-01 00:00:00'), Carbon::parse('2026-11-01 00:00:00'),
        );

        $dueSoon = $this->service->createPlan(
            $this->asset, null, 'Due soon', 3, now(), now(),
        );

        $scheduled = $this->service->createPlan(
            $this->asset, null, 'Scheduled', 365, now(), now(),
        );

        $noDue = $this->service->createPlan($this->asset, null, 'No due', 30, now(), now());
        $noDue->update(['next_due_at' => null]);

        $this->assertSame(PmService::STATE_OVERDUE, $this->service->statusFor($overdue)['state']);
        $this->assertTrue($this->service->statusFor($overdue)['overdue']);
        $this->assertSame(PmService::STATE_DUE_SOON, $this->service->statusFor($dueSoon)['state']);
        $this->assertSame(PmService::STATE_SCHEDULED, $this->service->statusFor($scheduled)['state']);
        $this->assertSame(PmService::STATE_NO_DUE_DATE, $this->service->statusFor($noDue)['state']);
    }

    public function test_a_category_plan_reports_its_category_target(): void
    {
        $plan = $this->service->createPlan(
            null,
            $this->category,
            'Category PM',
            30,
            now(),
            now(),
        );

        $this->assertSame('category', $plan->targetType());
        $this->assertStringContainsString('X-Ray', $plan->targetLabel());
        $this->assertStringContainsString('(category)', $plan->targetLabel());
    }
}
