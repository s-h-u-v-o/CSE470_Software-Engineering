<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\CalibrationRecord;
use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmDeferralService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * F13: PM deferral request, supervisor decision and the calibration/safety guard.
 *
 * The original due date is a snapshot. Approving a deferral stores a separate
 * revised date; the plan's `next_due_at` is never edited by this workflow.
 */
class PmDeferralServiceTest extends TestCase
{
    use RefreshDatabase;

    private PmDeferralService $service;

    private AssetCategory $category;

    private Asset $asset;

    private User $engineer;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $this->service = app(PmDeferralService::class);
        $this->category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-XR-F13-001',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $this->supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- request ---------------------------------------------------------

    public function test_a_request_snapshots_the_due_date_and_does_not_change_the_plan(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');

        $deferral = $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-27 10:00:00'),
            'Replacement probe is on back order.',
        );

        $this->assertSame(PmDeferral::STATUS_PENDING, $deferral->status);
        $this->assertSame('2026-12-20 10:00:00', $deferral->original_due_at->toDateTimeString());
        $this->assertSame('2026-12-27 10:00:00', $deferral->requested_revised_due_at->toDateTimeString());
        $this->assertNull($deferral->approved_revised_due_at);
        $this->assertSame($this->engineer->id, $deferral->requested_by);
        $this->assertSame('2026-12-12 10:00:00', $deferral->requested_at->toDateTimeString());

        $plan->refresh();
        $this->assertSame('2026-12-20 10:00:00', $plan->next_due_at->toDateTimeString());

        $this->assertSame(1, AuditEntry::query()->where('event_type', 'pm_deferral.requested')->count());
    }

    public function test_a_revised_date_must_be_after_the_original_due_date(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');

        $this->expectException(InvalidArgumentException::class);

        $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-19 10:00:00'),
            'Backdated request that should be refused.',
        );
    }

    public function test_a_revised_date_must_be_in_the_future(): void
    {
        $plan = $this->plan('2026-12-01 10:00:00');

        $this->expectException(InvalidArgumentException::class);

        $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-05 10:00:00'),
            'The proposed date is already in the past.',
        );
    }

    public function test_the_reason_must_be_long_enough(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');

        try {
            $this->service->request($plan, $this->engineer, Carbon::parse('2026-12-27 10:00:00'), 'too short');
            $this->fail('Expected a validation exception.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $this->assertSame(0, PmDeferral::count());
    }

    public function test_only_an_engineer_supervisor_or_administrator_may_request(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $clerk = User::factory()->create(['role' => Role::DEPARTMENT_USER]);

        $this->expectException(AuthorizationException::class);

        $this->service->request(
            $plan,
            $clerk,
            Carbon::parse('2026-12-27 10:00:00'),
            'A department user may not file this request.',
        );
    }

    public function test_only_one_request_may_be_pending_per_plan(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');

        $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-27 10:00:00'),
            'First request is still awaiting a decision.',
        );

        $this->expectException(InvalidArgumentException::class);

        $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2027-01-05 10:00:00'),
            'A second request while the first is pending.',
        );
    }

    public function test_a_plan_without_a_due_date_cannot_be_deferred(): void
    {
        $plan = $this->plan(null);

        $this->expectException(InvalidArgumentException::class);

        $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-27 10:00:00'),
            'There is no due date to move.',
        );
    }

    // ---- approval --------------------------------------------------------

    public function test_a_supervisor_can_approve_and_the_original_due_date_is_kept(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $approved = $this->service->approve($request, $this->supervisor, 'Vendor visit confirmed.');

        $this->assertTrue($approved->isApproved());
        $this->assertSame('2026-12-27 10:00:00', $approved->approved_revised_due_at->toDateTimeString());
        $this->assertSame($this->supervisor->id, $approved->decided_by);
        $this->assertSame('2026-12-12 10:00:00', $approved->decided_at->toDateTimeString());
        $this->assertSame('Vendor visit confirmed.', $approved->decision_note);

        $plan->refresh();
        $this->assertSame('2026-12-20 10:00:00', $plan->next_due_at->toDateTimeString());

        $this->assertSame(1, AuditEntry::query()->where('event_type', 'pm_deferral.approved')->count());
    }

    public function test_the_requester_cannot_decide_their_own_request(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->service->request(
            $plan,
            $this->supervisor,
            Carbon::parse('2026-12-27 10:00:00'),
            'Supervisor files the request in this scenario.',
        );

        $this->expectException(AuthorizationException::class);

        $this->service->approve($request, $this->supervisor);
    }

    public function test_an_engineer_cannot_approve_or_reject(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $this->expectException(AuthorizationException::class);

        $this->service->approve($request, $this->engineer);
    }

    public function test_a_rejection_keeps_the_original_due_date(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $rejected = $this->service->reject($request, $this->supervisor, 'Parts are available now.');

        $this->assertTrue($rejected->isRejected());
        $this->assertNull($rejected->approved_revised_due_at);
        $this->assertSame($this->supervisor->id, $rejected->decided_by);
        $this->assertNotNull($rejected->decided_at);

        $plan->refresh();
        $this->assertSame('2026-12-20 10:00:00', $plan->next_due_at->toDateTimeString());
        $this->assertSame(1, AuditEntry::query()->where('event_type', 'pm_deferral.rejected')->count());
    }

    public function test_a_decided_request_cannot_be_decided_again(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);
        $this->service->approve($request, $this->supervisor);

        $this->expectException(InvalidArgumentException::class);

        $this->service->reject($request->refresh(), $this->supervisor);
    }

    public function test_a_completion_after_the_request_makes_it_stale(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        // Simulate a PM completion that advanced the stored due date.
        $plan->update(['next_due_at' => Carbon::parse('2027-01-20 10:00:00')]);

        $this->expectException(InvalidArgumentException::class);

        $this->service->approve($request, $this->supervisor);
    }

    public function test_a_revised_date_that_passed_while_pending_is_refused(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00'));

        $this->expectException(InvalidArgumentException::class);

        $this->service->approve($request, $this->supervisor);
    }

    public function test_an_approved_deferral_suppresses_the_overdue_state_until_its_revised_date(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $approved = $this->service->approve($this->request($plan), $this->supervisor);

        $this->assertNotNull($this->service->activeFor($plan));

        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));

        $this->assertNull($this->service->activeFor($plan->refresh()));
        $summary = $this->service->summaryFor($plan);
        $this->assertSame('expired', $summary['state']);
        $this->assertTrue($summary['effective_due_at']->equalTo($approved->approved_revised_due_at));
    }

    // ---- calibration/safety guard ---------------------------------------

    public function test_a_failed_calibration_on_the_asset_blocks_approval(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $this->calibration('fail', '2026-12-01 09:00:00', '2027-06-01 09:00:00');

        try {
            $this->service->approve($request, $this->supervisor);
            $this->fail('Expected the calibration guard to refuse approval.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('blocked', $e->getMessage());
            $this->assertStringContainsString('calibration', $e->getMessage());
        }

        $this->assertTrue($request->refresh()->isPending());
        $this->assertSame('2026-12-20 10:00:00', $plan->refresh()->next_due_at->toDateTimeString());
    }

    public function test_an_expired_calibration_on_the_asset_blocks_approval(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $this->calibration('pass', '2025-12-01 09:00:00', '2026-12-01 09:00:00');

        $this->expectException(InvalidArgumentException::class);

        $this->service->approve($request, $this->supervisor);
    }

    public function test_a_failed_calibration_on_any_asset_in_the_category_blocks_a_category_plan(): void
    {
        $categoryPlan = PmPlan::create([
            'asset_category_id' => $this->category->id,
            'name' => 'Category PM',
            'is_active' => true,
            'next_due_at' => Carbon::parse('2026-12-20 10:00:00'),
        ]);
        $request = $this->service->request(
            $categoryPlan,
            $this->engineer,
            Carbon::parse('2026-12-27 10:00:00'),
            'A category-wide deferral request.',
        );

        $other = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'X-Ray 02',
            'serial_number' => 'SN-XR-F13-002',
            'lifecycle_state' => 'commissioned',
        ]);
        CalibrationRecord::create([
            'asset_id' => $other->id,
            'check_type' => 'safety',
            'checked_at' => Carbon::parse('2026-12-02 09:00:00'),
            'valid_until' => Carbon::parse('2027-06-02 09:00:00'),
            'result' => 'fail',
        ]);

        $this->expectException(InvalidArgumentException::class);

        $this->service->approve($request, $this->supervisor);
    }

    public function test_a_current_passing_calibration_does_not_block_approval(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $this->calibration('pass', '2026-12-01 09:00:00', '2027-06-01 09:00:00');

        $this->assertTrue($this->service->approve($request, $this->supervisor)->isApproved());
    }

    public function test_a_passing_calibration_without_validity_date_blocks_approval(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);
        $this->calibration('pass', '2026-12-01 09:00:00', null);

        try {
            $this->service->approve($request, $this->supervisor);
            $this->fail('Expected missing calibration validity to block approval.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('no validity end date', $exception->getMessage());
        }

        $this->assertTrue($request->refresh()->isPending());
    }

    public function test_a_newer_passing_check_supersedes_an_older_failure_for_the_same_check_type(): void
    {
        $plan = $this->plan('2026-12-20 10:00:00');
        $request = $this->request($plan);

        $this->calibration('fail', '2026-11-01 09:00:00', '2027-06-01 09:00:00');
        $this->calibration('pass', '2026-12-01 09:00:00', '2027-06-01 09:00:00');

        $this->assertTrue($this->service->approve($request, $this->supervisor)->isApproved());
    }

    // ---- helpers ---------------------------------------------------------

    private function plan(?string $dueAt): PmPlan
    {
        return PmPlan::create([
            'asset_id' => $this->asset->id,
            'name' => 'X-Ray PM',
            'is_active' => true,
            'next_due_at' => $dueAt === null ? null : Carbon::parse($dueAt),
        ]);
    }

    private function request(PmPlan $plan): PmDeferral
    {
        return $this->service->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-27 10:00:00'),
            'Spare parts are delayed by the vendor.',
        );
    }

    private function calibration(string $result, string $checkedAt, ?string $validUntil): CalibrationRecord
    {
        return CalibrationRecord::create([
            'asset_id' => $this->asset->id,
            'check_type' => 'calibration',
            'checked_at' => Carbon::parse($checkedAt),
            'valid_until' => $validUntil === null ? null : Carbon::parse($validUntil),
            'result' => $result,
        ]);
    }
}
