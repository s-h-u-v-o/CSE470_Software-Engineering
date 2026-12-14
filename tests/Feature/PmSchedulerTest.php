<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\PmPlan;
use App\Models\RosterShift;
use App\Models\User;
use App\Services\PmDeferralService;
use App\Services\PmScheduler;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PmSchedulerTest extends TestCase
{
    use RefreshDatabase;

    private PmService $pmService;

    private PmScheduler $scheduler;

    private AssetCategory $xray;

    private AssetCategory $ecg;

    private Asset $xrayAsset;

    private Asset $ecgAsset;

    private User $engineerA;

    private User $engineerB;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 08:00:00'));

        $this->pmService = app(PmService::class);
        $this->scheduler = app(PmScheduler::class);

        $this->xray = AssetCategory::create(['name' => 'X-Ray']);
        $this->ecg = AssetCategory::create(['name' => 'ECG']);
        $this->xrayAsset = Asset::create([
            'asset_category_id' => $this->xray->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'XR-SCH-001',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->ecgAsset = Asset::create([
            'asset_category_id' => $this->ecg->id,
            'name' => 'ECG 01',
            'serial_number' => 'ECG-SCH-001',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->engineerA = User::factory()->create(['role' => Role::ENGINEER, 'name' => 'Engineer A']);
        $this->engineerB = User::factory()->create(['role' => Role::ENGINEER, 'name' => 'Engineer B']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_greedy_schedule_is_conflict_free_and_respects_skill_and_roster_constraints(): void
    {
        $this->authorizeEngineer($this->engineerA, $this->xray);
        $this->authorizeEngineer($this->engineerB, $this->ecg);
        $this->shift($this->engineerA, '2026-12-15 08:00:00', '2026-12-15 12:00:00');
        $this->shift($this->engineerB, '2026-12-15 08:00:00', '2026-12-15 12:00:00');

        $this->makePlan($this->xrayAsset, null, 'X-Ray PM', 30, '2026-12-15 09:00:00', 60, 5);
        $this->makePlan($this->ecgAsset, null, 'ECG PM', 30, '2026-12-15 09:30:00', 60, 3);

        $result = $this->scheduler->build();
        $greedy = collect($result['greedy']);

        $this->assertCount(2, $greedy);
        $this->assertTrue($greedy->every(fn ($row) => $row['status'] === 'scheduled'));

        $xray = $greedy->firstWhere('plan_name', 'X-Ray PM');
        $ecg = $greedy->firstWhere('plan_name', 'ECG PM');

        $this->assertSame($this->engineerA->id, $xray['engineer_id']);
        $this->assertSame($this->engineerB->id, $ecg['engineer_id']);
        $this->assertSame(0, $xray['tardiness_minutes']);
        $this->assertSame(0, $ecg['tardiness_minutes']); // both fit within their own windows
        $this->assertSame(0, $result['comparison']['greedy_objective']);
        $this->assertSame(0.0, $result['comparison']['optimality_gap_percent']);
        $this->assertSame($result['comparison']['brute_force_objective'], $result['comparison']['greedy_objective']);
    }

    public function test_greedy_beats_naive_baseline_under_contention_and_reports_objectives(): void
    {
        $this->authorizeEngineer($this->engineerA, $this->xray);
        $this->authorizeEngineer($this->engineerA, $this->ecg);
        $this->shift($this->engineerA, '2026-12-15 08:00:00', '2026-12-15 18:00:00');

        // Real contention: one engineer, three due tasks. Naive EDD does the
        // low-weight task first and makes the critical task very tardy.
        $this->makePlan($this->xrayAsset, null, 'Low X-Ray', 30, '2026-12-15 09:00:00', 60, 1);
        $this->makePlan($this->ecgAsset, null, 'Critical ECG', 30, '2026-12-15 09:10:00', 60, 10);
        $this->makePlan($this->xrayAsset, null, 'Medium X-Ray', 30, '2026-12-15 09:20:00', 60, 3);

        $result = $this->scheduler->build();
        $greedy = collect($result['greedy']);

        $this->assertCount(3, $greedy);
        $this->assertTrue($greedy->every(fn ($row) => $row['status'] === 'scheduled'));

        // No double booking.
        $sorted = $greedy->sortBy(fn ($row) => $row['start_at']->timestamp)->values();
        for ($i = 1; $i < $sorted->count(); $i++) {
            $this->assertTrue(
                $sorted[$i - 1]['end_at']->lte($sorted[$i]['start_at']),
                'Engineer was double-booked.'
            );
        }

        $this->assertLessThan(
            $result['comparison']['baseline_objective'],
            $result['comparison']['greedy_objective'],
            'Greedy should beat the naive baseline on this contended instance.'
        );
        $this->assertNotNull($result['comparison']['brute_force_objective']);
        $this->assertSame($result['comparison']['brute_force_objective'], $result['comparison']['greedy_objective']);
        $this->assertSame(0.0, $result['comparison']['optimality_gap_percent']);
    }

    public function test_brute_force_runs_only_for_small_instances(): void
    {
        $this->authorizeEngineer($this->engineerA, $this->xray);
        $this->shift($this->engineerA, '2026-12-15 08:00:00', '2026-12-16 18:00:00');

        for ($i = 1; $i <= 7; $i++) {
            $asset = Asset::create([
                'asset_category_id' => $this->xray->id,
                'name' => "X-Ray $i",
                'serial_number' => "XR-SCH-10$i",
                'lifecycle_state' => 'commissioned',
            ]);
            $this->makePlan($asset, null, "Plan $i", 30, '2026-12-15 09:00:00', 30, 1);
        }

        $result = $this->scheduler->build();

        $this->assertCount(7, $result['tasks']);
        $this->assertFalse($result['comparison']['brute_force_eligible']);
        $this->assertNull($result['brute_force']);
        $this->assertNull($result['comparison']['brute_force_objective']);
    }

    public function test_unskilled_or_unrostered_work_is_not_scheduled(): void
    {
        $this->authorizeEngineer($this->engineerA, $this->xray); // no ECG auth
        $this->shift($this->engineerA, '2026-12-15 08:00:00', '2026-12-15 12:00:00');

        $this->makePlan($this->ecgAsset, null, 'ECG PM', 30, '2026-12-15 09:00:00', 60, 5);

        $result = $this->scheduler->build();
        $row = $result['greedy'][0];

        $this->assertSame('unscheduled', $row['status']);
        $this->assertStringContainsString('No authorized biomedical engineer', $row['note']);
        $this->assertSame(0, $result['comparison']['greedy_objective']);
    }

    public function test_active_deferral_uses_revised_due_date_for_tardiness(): void
    {
        $this->authorizeEngineer($this->engineerA, $this->xray);
        $this->shift($this->engineerA, '2026-12-15 08:00:00', '2026-12-15 12:00:00');

        $plan = $this->makePlan($this->xrayAsset, null, 'Deferred X-Ray PM', 30, '2026-12-15 09:00:00', 60, 2);

        // Approve a deferral to 12:00 so an 09:00-10:00 slot is not tardy.
        $requester = User::factory()->create(['role' => Role::ENGINEER]);
        $supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $deferral = app(PmDeferralService::class)->request(
            $plan,
            $requester,
            Carbon::parse('2026-12-15 12:00:00'),
            'Vendor calibration tool unavailable until noon.'
        );
        app(PmDeferralService::class)->approve($deferral, $supervisor);

        $result = $this->scheduler->build();
        $row = $result['greedy'][0];

        $this->assertSame('scheduled', $row['status']);
        $this->assertTrue($row['deferred']);
        $this->assertSame('2026-12-15 12:00:00', $row['due_at']->format('Y-m-d H:i:s'));
        $this->assertSame(0, $row['tardiness_minutes']);
    }

    private function makePlan($asset, $category, string $name, int $intervalDays, string $dueAt, int $durationMinutes, int $weight): PmPlan
    {
        $lastCompleted = Carbon::parse($dueAt)->subDays($intervalDays);

        return $this->pmService->createPlan(
            $asset,
            $category,
            $name,
            $intervalDays,
            $lastCompleted->copy()->subDay(),
            $lastCompleted,
            $this->engineerA->id,
            null,
            $durationMinutes,
            $weight
        );
    }

    private function authorizeEngineer(User $engineer, AssetCategory $category): void
    {
        OperatorAuthorization::create([
            'user_id' => $engineer->id,
            'asset_category_id' => $category->id,
            'valid_from' => Carbon::parse('2026-01-01 00:00:00'),
            'valid_to' => Carbon::parse('2027-01-01 00:00:00'),
        ]);
    }

    private function shift(User $engineer, string $start, string $end): void
    {
        RosterShift::create([
            'user_id' => $engineer->id,
            'start_time' => Carbon::parse($start),
            'end_time' => Carbon::parse($end),
        ]);
    }
}
