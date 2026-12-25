<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CalibrationRecord;
use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmDeferralService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * F13 HTTP surface: request a deferral from the PM page and decide it from the
 * approval queue.
 */
class PmDeferralHttpTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;

    private User $engineer;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));

        $category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'SN-XR-F13-HTTP',
            'lifecycle_state' => 'commissioned',
        ]);
        $this->engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $this->supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $this->actingAs($this->engineer);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_page_shows_the_deferral_workflow(): void
    {
        $this->plan();

        $this->get(route('pm.plans'))
            ->assertOk()
            ->assertSee('Deferral approvals')
            ->assertSee('Submit deferral request')
            ->assertSee('No deferral requests yet');
    }

    public function test_an_engineer_can_submit_a_request_through_http(): void
    {
        $plan = $this->plan();

        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.store', $plan), [
            'revised_due_at' => '2026-12-27 10:00:00',
            'reason' => 'Spare parts are delayed by the vendor.',
            'acting_user_id' => $this->supervisor->id,
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('pm_deferrals', [
            'pm_plan_id' => $plan->id,
            'status' => PmDeferral::STATUS_PENDING,
            'original_due_at' => '2026-12-20 10:00:00',
            'requested_revised_due_at' => '2026-12-27 10:00:00',
            'requested_by' => $this->engineer->id,
        ]);

        $this->assertSame('2026-12-20 10:00:00', $plan->refresh()->next_due_at->toDateTimeString());
    }

    public function test_the_page_shows_a_pending_request_and_its_blocking_calibration(): void
    {
        $plan = $this->plan();
        $this->request($plan);
        $this->calibration('fail');

        $this->get(route('pm.plans'))
            ->assertOk()
            ->assertSee('Pending approval')
            ->assertSee('A deferral cannot override a blocking calibration or safety condition')
            ->assertSee('Deferral #');
    }

    public function test_a_supervisor_can_approve_through_http_without_changing_the_due_date(): void
    {
        $plan = $this->plan();
        $deferral = $this->request($plan);

        $this->actingAs($this->supervisor);
        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.approve', $deferral), [
            'acting_user_id' => $this->engineer->id,
            'note' => 'Vendor visit confirmed.',
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('success');

        $deferral->refresh();
        $this->assertTrue($deferral->isApproved());
        $this->assertSame('2026-12-27 10:00:00', $deferral->approved_revised_due_at->toDateTimeString());
        $this->assertSame($this->supervisor->id, $deferral->decided_by);
        $this->assertSame('2026-12-12 10:00:00', $deferral->decided_at->toDateTimeString());
        $this->assertSame('2026-12-20 10:00:00', $plan->refresh()->next_due_at->toDateTimeString());

        $this->get(route('pm.plans'))
            ->assertOk()
            ->assertSee('Revised to Dec 27, 2026 10:00')
            ->assertSee('Vendor visit confirmed.');
    }

    public function test_a_rejection_through_http_keeps_the_original_schedule(): void
    {
        $plan = $this->plan();
        $deferral = $this->request($plan);

        $this->actingAs($this->supervisor);
        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.reject', $deferral), [
            'acting_user_id' => $this->engineer->id,
            'note' => 'Parts arrived early.',
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('success');

        $this->assertTrue($deferral->refresh()->isRejected());
        $this->assertNull($deferral->approved_revised_due_at);
        $this->assertSame('2026-12-20 10:00:00', $plan->refresh()->next_due_at->toDateTimeString());
    }

    public function test_an_engineer_cannot_approve_through_http(): void
    {
        $plan = $this->plan();
        $deferral = $this->request($plan);

        $this->actingAs($this->engineer);
        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.approve', $deferral), [
            'acting_user_id' => $this->supervisor->id,
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('error');
        $this->assertTrue($deferral->refresh()->isPending());
    }

    public function test_the_requester_cannot_approve_their_own_request_through_http(): void
    {
        $plan = $this->plan();
        $deferral = app(PmDeferralService::class)->request(
            $plan,
            $this->supervisor,
            Carbon::parse('2026-12-27 10:00:00'),
            'Supervisor files the request in this scenario.',
        );

        $this->actingAs($this->supervisor);
        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.approve', $deferral), [
            'acting_user_id' => $this->supervisor->id,
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('error', 'The requester cannot approve or reject their own deferral.');
        $this->assertTrue($deferral->refresh()->isPending());
    }

    public function test_a_blocking_calibration_refuses_approval_through_http(): void
    {
        $plan = $this->plan();
        $deferral = $this->request($plan);
        $this->calibration('fail');

        $this->actingAs($this->supervisor);
        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.approve', $deferral), [
            'acting_user_id' => $this->supervisor->id,
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('error');
        $this->assertTrue($deferral->refresh()->isPending());
        $this->assertSame('2026-12-20 10:00:00', $plan->refresh()->next_due_at->toDateTimeString());
    }

    public function test_a_revised_date_before_the_original_is_refused_through_http(): void
    {
        $plan = $this->plan();

        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.store', $plan), [
            'revised_due_at' => '2026-12-19 10:00:00',
            'reason' => 'This date is earlier than the original due date.',
        ]);

        $response->assertRedirect(route('pm.plans'));
        $response->assertSessionHas('error');
        $this->assertSame(0, PmDeferral::count());
    }

    public function test_the_reason_is_required_and_has_a_minimum_length(): void
    {
        $plan = $this->plan();

        $response = $this->from(route('pm.plans'))->post(route('pm.deferrals.store', $plan), [
            'revised_due_at' => '2026-12-27 10:00:00',
            'reason' => 'short',
        ]);

        $response->assertSessionHasErrors('reason');
        $this->assertSame(0, PmDeferral::count());
    }

    // ---- helpers ---------------------------------------------------------

    private function plan(): PmPlan
    {
        return PmPlan::create([
            'asset_id' => $this->asset->id,
            'name' => 'X-Ray PM',
            'is_active' => true,
            'next_due_at' => Carbon::parse('2026-12-20 10:00:00'),
        ]);
    }

    private function request(PmPlan $plan): PmDeferral
    {
        return app(PmDeferralService::class)->request(
            $plan,
            $this->engineer,
            Carbon::parse('2026-12-27 10:00:00'),
            'Spare parts are delayed by the vendor.',
        );
    }

    private function calibration(string $result): CalibrationRecord
    {
        return CalibrationRecord::create([
            'asset_id' => $this->asset->id,
            'check_type' => 'calibration',
            'checked_at' => Carbon::parse('2026-12-01 09:00:00'),
            'valid_until' => Carbon::parse('2027-06-01 09:00:00'),
            'result' => $result,
        ]);
    }
}
