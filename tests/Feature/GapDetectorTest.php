<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetHold;
use App\Models\CalibrationRecord;
use App\Models\CommissioningChecklist;
use App\Models\GapFinding;
use App\Models\OperatorAuthorization;
use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\Receiving;
use App\Models\RosterShift;
use App\Models\SlaPause;
use App\Models\SlaPolicy;
use App\Models\StatusEvent;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Models\WarrantyTerm;
use App\Services\GapDetector;
use App\Services\Gaps\GapFindingData;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/** F25: gap detection. Each enabled code needs a positive and a negative case. */
class GapDetectorTest extends TestCase
{
    use RefreshDatabase;

    private GapDetector $detector;

    private AssetCategory $category;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-09 09:00:00'));
        config(['gaps.crated_days' => 30, 'gaps.unassigned_hours' => 24]);
        $this->detector = app(GapDetector::class);
        $this->category = AssetCategory::create(['name' => 'X-Ray']);
        $this->user = User::factory()->create();
        $this->user->role = Role::SUPERVISOR;
        $this->user->save();
    }

    // ---- staging -------------------------------------------------------

    public function test_gap_rules_are_enabled_only_when_their_dependencies_are_present(): void
    {
        $result = $this->detector->detect();

        $this->assertEqualsCanonicalizing(
            ['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9', 'G10'],
            $result['enabled']
        );
        $this->assertSame([], $result['not_enabled']);
        $this->assertSame([], $result['findings']);
    }

    // ---- G1 -------------------------------------------------------------

    public function test_g1_flags_an_asset_crated_longer_than_the_threshold(): void
    {
        $asset = $this->assetCreatedDaysAgo(1, 'received_crated');
        $this->receiveAssetDaysAgo($asset, 31);

        $findings = $this->findingsFor('G1');

        $this->assertCount(1, $findings);
        $this->assertSame($asset->id, $findings[0]->subjectId);
        $this->assertStringContainsString("Asset #{$asset->id}", $findings[0]->message);
        $this->assertSame(now()->subDays(31)->toIso8601String(), $findings[0]->records['since']);
    }

    public function test_g1_ignores_recent_crates_and_assets_that_moved_on(): void
    {
        $recentCrate = $this->assetCreatedDaysAgo(90, 'received_crated');
        $this->receiveAssetDaysAgo($recentCrate, 5);
        $this->assetCreatedDaysAgo(90, 'installed');

        $this->assertSame([], $this->findingsFor('G1'));
    }

    public function test_g1_ignores_crated_assets_without_a_receiving_record(): void
    {
        $this->assetCreatedDaysAgo(90, 'received_crated');

        $this->assertSame([], $this->findingsFor('G1'));
    }

    // ---- G2 -------------------------------------------------------------

    public function test_g2_flags_an_expired_term_on_an_uncommissioned_asset(): void
    {
        $asset = $this->assetCreatedDaysAgo(90, 'installed');
        $term = $this->warrantyTerm($asset, '2026-10-01');

        $findings = $this->findingsFor('G2');

        $this->assertCount(1, $findings);
        $this->assertSame($term->id, $findings[0]->subjectId);
        $this->assertSame($asset->id, $findings[0]->records['asset_id']);
    }

    public function test_g2_flags_an_expired_term_during_an_out_of_service_hold(): void
    {
        $asset = $this->assetCreatedDaysAgo(90, 'commissioned');
        $term = $this->warrantyTerm($asset, '2026-10-01');
        AssetHold::create([
            'asset_id' => $asset->id,
            'type' => 'out_of_service',
            'reason' => 'Repair',
            'started_at' => now()->subDay(),
            'actor_id' => $this->user->id,
        ]);

        $findings = $this->findingsFor('G2');

        $this->assertCount(1, $findings);
        $this->assertSame($term->id, $findings[0]->subjectId);
        $this->assertTrue($findings[0]->records['out_of_service']);
    }

    public function test_g2_ignores_current_terms_and_expired_terms_on_available_assets(): void
    {
        $uncommissioned = $this->assetCreatedDaysAgo(90, 'installed');
        $this->warrantyTerm($uncommissioned, '2026-12-31');

        $commissioned = $this->assetCreatedDaysAgo(90, 'commissioned');
        $this->warrantyTerm($commissioned, '2026-10-01');

        $this->assertSame([], $this->findingsFor('G2'));
    }

    // ---- G3 -------------------------------------------------------------

    public function test_g3_flags_a_ticket_unassigned_beyond_the_threshold(): void
    {
        $ticket = $this->ticket('reported', null, hoursAgo: 25);

        $findings = $this->findingsFor('G3');

        $this->assertCount(1, $findings);
        $this->assertSame($ticket->id, $findings[0]->subjectId);
    }

    public function test_g3_ignores_recent_assigned_and_closed_tickets(): void
    {
        $this->ticket('reported', null, hoursAgo: 2);
        $this->ticket('assigned', $this->user->id, hoursAgo: 100);
        $this->ticket('closed', null, hoursAgo: 100);

        $this->assertSame([], $this->findingsFor('G3'));
    }

    // ---- G4 -------------------------------------------------------------

    public function test_g4_flags_breached_sla_clocks_without_escalations(): void
    {
        $this->setMajorSlaPolicy();
        $ticket = $this->ticket('reported', null, hoursAgo: 3);

        $findings = $this->findingsFor('G4');

        $this->assertCount(2, $findings);
        $this->assertEqualsCanonicalizing(
            [$ticket->id, $ticket->id],
            array_map(fn ($finding) => $finding->records['ticket_id'], $findings)
        );
    }

    public function test_g4_ignores_unbreached_clocks_and_clocks_with_escalations(): void
    {
        $this->setMajorSlaPolicy();
        $this->ticket('reported', null, hoursAgo: 0);
        $breached = $this->ticket('reported', null, hoursAgo: 3);
        foreach (['response', 'resolution'] as $clock) {
            TicketEscalation::create([
                'ticket_id' => $breached->id,
                'clock' => $clock,
                'level' => 1,
                'to_role' => Role::SUPERVISOR,
                'elapsed_minutes' => 180,
                'target_minutes' => $clock === 'response' ? 30 : 60,
                'escalated_at' => now(),
            ]);
        }

        $this->assertSame([], $this->findingsFor('G4'));
    }

    // ---- G5 -------------------------------------------------------------

    public function test_g5_flags_an_overdue_plan_without_an_approved_deferral(): void
    {
        $plan = $this->overduePlan(Carbon::parse('2026-11-07 09:00:00'));

        $findings = $this->findingsFor('G5');

        $this->assertCount(1, $findings);
        $this->assertSame('pm_plan', $findings[0]->subjectType);
        $this->assertSame($plan->id, $findings[0]->subjectId);
        $this->assertStringContainsString('no approved deferral', $findings[0]->message);
    }

    public function test_g5_ignores_a_pending_deferral_request(): void
    {
        $plan = $this->overduePlan(Carbon::parse('2026-11-07 09:00:00'));

        PmDeferral::create([
            'pm_plan_id' => $plan->id,
            'status' => PmDeferral::STATUS_PENDING,
            'reason' => 'Spare parts are on back order.',
            'original_due_at' => $plan->next_due_at,
            'requested_revised_due_at' => Carbon::parse('2026-11-20 09:00:00'),
            'requested_by' => $this->user->id,
            'requested_at' => now(),
        ]);

        $this->assertCount(1, $this->findingsFor('G5'));
    }

    public function test_g5_ignores_a_rejected_deferral_request(): void
    {
        $plan = $this->overduePlan(Carbon::parse('2026-11-07 09:00:00'));

        PmDeferral::create([
            'pm_plan_id' => $plan->id,
            'status' => PmDeferral::STATUS_REJECTED,
            'reason' => 'Vendor could not confirm a date.',
            'original_due_at' => $plan->next_due_at,
            'requested_revised_due_at' => Carbon::parse('2026-11-20 09:00:00'),
            'requested_by' => $this->user->id,
            'requested_at' => now()->subDays(2),
            'decided_by' => $this->user->id,
            'decided_at' => now()->subDay(),
        ]);

        $this->assertCount(1, $this->findingsFor('G5'));
    }

    public function test_g5_is_suppressed_by_an_approved_covering_deferral(): void
    {
        $plan = $this->overduePlan(Carbon::parse('2026-11-07 09:00:00'));

        PmDeferral::create([
            'pm_plan_id' => $plan->id,
            'status' => PmDeferral::STATUS_APPROVED,
            'reason' => 'Replacement probe is scheduled to arrive.',
            'original_due_at' => $plan->next_due_at,
            'requested_revised_due_at' => Carbon::parse('2026-11-20 09:00:00'),
            'approved_revised_due_at' => Carbon::parse('2026-11-20 09:00:00'),
            'requested_by' => $this->user->id,
            'requested_at' => now()->subDay(),
            'decided_by' => $this->user->id,
            'decided_at' => now(),
        ]);

        $this->assertSame([], $this->findingsFor('G5'));
    }

    public function test_g5_returns_when_an_approved_deferral_reaches_its_revised_date(): void
    {
        $plan = $this->overduePlan(Carbon::parse('2026-11-01 09:00:00'));

        PmDeferral::create([
            'pm_plan_id' => $plan->id,
            'status' => PmDeferral::STATUS_APPROVED,
            'reason' => 'Vendor visit was moved twice.',
            'original_due_at' => $plan->next_due_at,
            'requested_revised_due_at' => Carbon::parse('2026-11-08 09:00:00'),
            'approved_revised_due_at' => Carbon::parse('2026-11-08 09:00:00'),
            'requested_by' => $this->user->id,
            'requested_at' => now()->subDay(),
            'decided_by' => $this->user->id,
            'decided_at' => now(),
        ]);

        $this->assertCount(1, $this->findingsFor('G5'));
    }

    public function test_g5_ignores_inactive_plans(): void
    {
        $this->overduePlan(Carbon::parse('2026-11-07 09:00:00'), active: false);

        $this->assertSame([], $this->findingsFor('G5'));
    }

    // ---- G6 -------------------------------------------------------------

    public function test_g6_flags_a_required_check_that_is_missing_failed_or_expired(): void
    {
        $this->category->update(['requires_calibration' => true]);
        $missing = $this->assetCreatedDaysAgo(1, 'commissioned');
        $failed = $this->assetCreatedDaysAgo(1, 'commissioned');
        $expired = $this->assetCreatedDaysAgo(1, 'commissioned');
        $undated = $this->assetCreatedDaysAgo(1, 'commissioned');
        $this->calibration($failed, 'safety', 'fail', null, now()->subDay());
        $this->calibration($expired, 'calibration', 'pass', now()->subDay(), now()->subDays(30));
        $this->calibration($undated, 'calibration', 'pass', null, now()->subDays(30));

        $findings = $this->findingsFor('G6');

        $this->assertCount(4, $findings);
        $this->assertEqualsCanonicalizing([
            'missing_record',
            'safety:'.$this->latestCalibration($failed)->id,
            'calibration:'.$this->latestCalibration($expired)->id,
            'calibration:'.$this->latestCalibration($undated)->id,
        ], array_map(fn ($finding) => $finding->detail, $findings));
        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->records['asset_id'] === $missing->id && $finding->records['calibration_record_ids'] === []
        ));
        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->records['asset_id'] === $failed->id && $finding->records['result'] === 'fail'
        ));
        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->records['asset_id'] === $expired->id
                && $finding->records['valid_until'] !== null
        ));
        $this->assertTrue(collect($findings)->contains(
            fn ($finding) => $finding->records['asset_id'] === $undated->id
                && $finding->records['valid_until'] === null
                && str_contains($finding->message, 'no validity end date')
        ));
    }

    public function test_g6_ignores_a_current_passing_check_and_categories_without_the_requirement(): void
    {
        $this->category->update(['requires_calibration' => true]);
        $current = $this->assetCreatedDaysAgo(1, 'commissioned');
        $this->calibration($current, 'calibration', 'pass', now()->addDay(), now()->subDay());

        $notRequired = AssetCategory::create(['name' => 'No Calibration']);
        Asset::create([
            'asset_category_id' => $notRequired->id,
            'name' => 'No calibration asset',
            'serial_number' => 'SN-NOCAL',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->assertSame([], $this->findingsFor('G6'));
    }

    // ---- G7 -------------------------------------------------------------

    public function test_g7_flags_a_commissioned_asset_with_no_mandatory_items(): void
    {
        $asset = $this->assetCreatedDaysAgo(1, 'commissioned');

        $findings = $this->findingsFor('G7');

        $this->assertCount(1, $findings);
        $this->assertSame($asset->id, $findings[0]->subjectId);
        $this->assertSame('no_mandatory_items', $findings[0]->detail);
    }

    public function test_g7_flags_a_commissioned_asset_with_a_failed_mandatory_item(): void
    {
        $asset = $this->assetCreatedDaysAgo(1, 'commissioned');
        CommissioningChecklist::create(['asset_id' => $asset->id, 'item_name' => 'Electrical safety', 'is_mandatory' => true, 'is_passed' => true]);
        CommissioningChecklist::create(['asset_id' => $asset->id, 'item_name' => 'Site readiness', 'is_mandatory' => true, 'is_passed' => false]);

        $findings = $this->findingsFor('G7');

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('Site readiness', $findings[0]->message);
    }

    public function test_g7_is_silent_when_every_mandatory_item_passed_or_the_asset_is_not_commissioned(): void
    {
        $good = $this->assetCreatedDaysAgo(1, 'commissioned');
        CommissioningChecklist::create(['asset_id' => $good->id, 'item_name' => 'Electrical safety', 'is_mandatory' => true, 'is_passed' => true]);
        CommissioningChecklist::create(['asset_id' => $good->id, 'item_name' => 'Optional label', 'is_mandatory' => false, 'is_passed' => false]);
        $this->assetCreatedDaysAgo(1, 'installed'); // not commissioned, no checklist: fine

        $this->assertSame([], $this->findingsFor('G7'));
    }

    // ---- G8 -------------------------------------------------------------

    public function test_g8_flags_a_retired_asset_with_an_open_ticket_or_active_hold(): void
    {
        $asset = $this->assetCreatedDaysAgo(10, 'retired');
        $ticket = $this->ticket('assigned', $this->user->id, hoursAgo: 5, asset: $asset);
        $hold = AssetHold::create([
            'asset_id' => $asset->id, 'type' => 'quarantine', 'reason' => 'x',
            'started_at' => now()->subDay(), 'actor_id' => $this->user->id,
        ]);

        $details = array_map(fn ($f) => $f->detail, $this->findingsFor('G8'));

        $this->assertContains("retired_open_ticket:{$ticket->id}", $details);
        $this->assertContains("retired_active_hold:{$hold->id}", $details);
    }

    public function test_g8_flags_a_work_state_ticket_without_an_assignee(): void
    {
        $ticket = $this->ticket('assigned', null, hoursAgo: 5);

        $findings = $this->findingsFor('G8');

        $this->assertCount(1, $findings);
        $this->assertSame($ticket->id, $findings[0]->subjectId);
        $this->assertSame('work_state_without_assignee', $findings[0]->detail);
    }

    public function test_g8_flags_a_closed_ticket_with_an_unresolved_sla_pause(): void
    {
        $ticket = $this->ticket('closed', $this->user->id, hoursAgo: 5);
        SlaPause::create([
            'ticket_id' => $ticket->id, 'reason_code' => 'parts', 'ticket_state' => 'awaiting_parts',
            'paused_at' => now()->subHours(4), 'paused_by' => $this->user->id, 'paused_by_role' => Role::SUPERVISOR,
        ]);

        $findings = $this->findingsFor('G8');

        $this->assertCount(1, $findings);
        $this->assertSame('closed_with_open_pause', $findings[0]->detail);
    }

    public function test_g8_flags_a_downtime_end_event_without_a_start(): void
    {
        $asset = $this->assetCreatedDaysAgo(10, 'commissioned');
        StatusEvent::create([
            'asset_id' => $asset->id, 'next_state' => 'downtime', 'occurred_at' => now(), 'recorded_at' => now(),
            'cause_type' => 'unplanned', 'downtime_action' => 'end', 'cause_key' => (string) Str::uuid(),
            'actor_id' => $this->user->id,
        ]);

        $findings = array_values(array_filter($this->findingsFor('G8'), fn ($f) => str_starts_with($f->detail, 'downtime:')));

        $this->assertCount(1, $findings);
        $this->assertSame($asset->id, $findings[0]->subjectId);
    }

    public function test_g8_is_silent_for_consistent_records(): void
    {
        $asset = $this->assetCreatedDaysAgo(10, 'commissioned');
        $this->ticket('assigned', $this->user->id, hoursAgo: 5, asset: $asset);
        $this->ticket('closed', $this->user->id, hoursAgo: 5, asset: $asset);

        $this->assertSame([], $this->findingsFor('G8'));
    }

    // ---- G10 ------------------------------------------------------------

    public function test_g10_flags_an_expired_authorization_for_a_rostered_operator(): void
    {
        $asset = $this->assetCreatedDaysAgo(1, 'commissioned');
        $authorization = $this->authorization($this->user, $this->category, now()->subYear(), now()->subDay());
        RosterShift::create([
            'user_id' => $this->user->id,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
        ]);

        $findings = $this->findingsFor('G10');

        $this->assertCount(1, $findings);
        $this->assertSame($authorization->id, $findings[0]->subjectId);
        $this->assertContains($asset->id, $findings[0]->records['asset_ids']);
    }

    public function test_g10_ignores_valid_authorizations_and_operators_not_currently_rostered(): void
    {
        $this->assetCreatedDaysAgo(1, 'commissioned');
        $expired = $this->authorization($this->user, $this->category, now()->subYear(), now()->subDay());
        $this->authorization($this->user, $this->category, now()->subDay(), now()->addYear());
        RosterShift::create([
            'user_id' => $this->user->id,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
        ]);

        $this->assertSame([], $this->findingsFor('G10'));

        $expired->delete();
        $this->authorization($this->user, $this->category, now()->subYear(), now()->subDay());
        RosterShift::query()->delete();

        $this->assertSame([], $this->findingsFor('G10'));
    }

    // ---- scan (persistence) ----------------------------------------------

    public function test_scan_stores_findings_updates_them_and_resolves_them_when_fixed(): void
    {
        $ticket = $this->ticket('reported', null, hoursAgo: 30);

        $this->detector->scan();
        $this->detector->scan();
        $this->assertSame(1, GapFinding::where('code', 'G3')->count()); // same fingerprint, not duplicated
        $this->assertNull(GapFinding::where('code', 'G3')->firstOrFail()->resolved_at);

        $ticket->assigned_to = $this->user->id;
        $ticket->state = 'assigned';
        $ticket->save();
        $this->detector->scan();

        $this->assertNotNull(GapFinding::where('code', 'G3')->firstOrFail()->resolved_at);
    }

    public function test_a_resolved_finding_reopens_if_the_problem_returns(): void
    {
        $ticket = $this->ticket('reported', null, hoursAgo: 30);
        $this->detector->scan();
        $ticket->update(['assigned_to' => $this->user->id, 'state' => 'assigned']);
        $this->detector->scan();
        $ticket->update(['assigned_to' => null, 'state' => 'reported']);
        $this->detector->scan();

        $this->assertSame(1, GapFinding::where('code', 'G3')->count());
        $this->assertNull(GapFinding::where('code', 'G3')->firstOrFail()->resolved_at);
    }

    // ---- helpers ---------------------------------------------------------

    /** @return list<GapFindingData> */
    private function findingsFor(string $code): array
    {
        return array_values(array_filter(
            $this->detector->detect()['findings'],
            fn ($finding) => $finding->code === $code
        ));
    }

    private function assetCreatedDaysAgo(int $days, string $state): Asset
    {
        $asset = Asset::create([
            'asset_category_id' => $this->category->id,
            'name' => 'Asset '.Str::random(4),
            'serial_number' => 'SN-'.Str::random(8),
            'lifecycle_state' => $state,
        ]);
        $asset->created_at = now()->subDays($days);
        $asset->save();

        return $asset;
    }

    private function receiveAssetDaysAgo(Asset $asset, int $days): void
    {
        Receiving::create([
            'asset_id' => $asset->id,
            'received_by' => $this->user->id,
            'received_date' => now()->subDays($days),
        ]);
    }

    private function warrantyTerm(Asset $asset, string $endDate): WarrantyTerm
    {
        return WarrantyTerm::create([
            'asset_id' => $asset->id,
            'provider_name' => 'Test Provider',
            'term_type' => 'warranty',
            'start_date' => '2026-01-01',
            'end_date' => $endDate,
        ]);
    }

    private function calibration(
        Asset $asset,
        string $type,
        string $result,
        ?Carbon $validUntil,
        Carbon $checkedAt
    ): CalibrationRecord {
        return CalibrationRecord::create([
            'asset_id' => $asset->id,
            'check_type' => $type,
            'checked_at' => $checkedAt,
            'valid_until' => $validUntil,
            'result' => $result,
        ]);
    }

    private function latestCalibration(Asset $asset): CalibrationRecord
    {
        return CalibrationRecord::where('asset_id', $asset->id)->latest('checked_at')->firstOrFail();
    }

    private function authorization(User $user, AssetCategory $category, Carbon $validFrom, Carbon $validTo): OperatorAuthorization
    {
        return OperatorAuthorization::create([
            'user_id' => $user->id,
            'asset_category_id' => $category->id,
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
        ]);
    }

    private function setMajorSlaPolicy(): void
    {
        SlaPolicy::updateOrCreate(
            ['severity' => 'major'],
            ['response_minutes' => 30, 'resolution_minutes' => 60, 'pause_allowed' => true]
        );
    }

    private function overduePlan(Carbon $dueAt, bool $active = true): PmPlan
    {
        $asset = $this->assetCreatedDaysAgo(1, 'commissioned');

        return PmPlan::create([
            'asset_id' => $asset->id,
            'name' => 'G5 PM '.Str::random(4),
            'is_active' => $active,
            'next_due_at' => $dueAt,
        ]);
    }

    private function ticket(string $state, ?int $assignee, int $hoursAgo, ?Asset $asset = null): Ticket
    {
        $asset ??= $this->assetCreatedDaysAgo(1, 'installed');
        $at = now()->subHours($hoursAgo);

        return Ticket::create([
            'asset_id' => $asset->id,
            'reported_by' => $this->user->id,
            'assigned_to' => $assignee,
            'state' => $state,
            'severity' => 'major',
            'description' => 'Test fault',
            'occurred_at' => $at,
            'recorded_at' => $at,
        ]);
    }
}
