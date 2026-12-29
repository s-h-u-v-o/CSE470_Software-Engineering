<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CalibrationRecord;
use App\Models\CommissioningChecklist;
use App\Models\GapFinding;
use App\Models\OperatorAuthorization;
use App\Models\PmPlan;
use App\Models\RosterShift;
use App\Models\StatusEvent;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WarrantyTerm;
use App\Services\CorrectiveActionService;
use App\Services\EscalationService;
use App\Services\GapDetector;
use App\Services\PmDeferralService;
use App\Services\PmService;
use App\Services\ReminderService;
use App\Support\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create Users (with roles from Member C's migration)
        $admin = User::create(['name' => 'Admin User', 'email' => 'admin@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::ADMINISTRATOR]);
        $engineer = User::create(['name' => 'Biomed Engineer', 'email' => 'engineer@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::ENGINEER]);
        $supervisor = User::create(['name' => 'Supervisor', 'email' => 'supervisor@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::SUPERVISOR]);
        $storeKeeper = User::create(['name' => 'Store Keeper', 'email' => 'storekeeper@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::STORE_KEEPER]);
        $auditor = User::create(['name' => 'Auditor', 'email' => 'auditor@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::AUDITOR]);
        $operator = User::create(['name' => 'X-Ray Operator', 'email' => 'operator@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::DEPARTMENT_USER]);
        $unrosteredOperator = User::create(['name' => 'Unrostered Op', 'email' => 'unrostered@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::DEPARTMENT_USER]);

        // 2. Create Asset Categories
        $xray = AssetCategory::create(['name' => 'X-Ray', 'description' => 'X-Ray Machines', 'requires_calibration' => true]);
        $ultrasound = AssetCategory::create(['name' => 'Ultrasound', 'description' => 'Ultrasound Scanners', 'requires_calibration' => false]);
        $ecg = AssetCategory::create(['name' => 'ECG', 'description' => 'Electrocardiograms', 'requires_calibration' => true]);

        // 3. Create Assets & Checklists
        // Asset 1: Fully commissioned and staffed (Ready for use)
        $asset1 = Asset::create(['asset_category_id' => $xray->id, 'name' => 'X-Ray Machine 01', 'serial_number' => 'SN-XR-001', 'lifecycle_state' => 'commissioned']);
        CommissioningChecklist::create(['asset_id' => $asset1->id, 'item_name' => 'Electrical Safety', 'is_mandatory' => true, 'is_passed' => true, 'checked_by' => $engineer->id]);

        // Asset 2: Commissioned but has a CRITICAL blocking ticket
        $asset2 = Asset::create(['asset_category_id' => $ultrasound->id, 'name' => 'Ultrasound 02', 'serial_number' => 'SN-US-002', 'lifecycle_state' => 'commissioned']);
        CommissioningChecklist::create(['asset_id' => $asset2->id, 'item_name' => 'Site Readiness', 'is_mandatory' => true, 'is_passed' => true, 'checked_by' => $engineer->id]);

        Ticket::create([
            'asset_id' => $asset2->id, 'reported_by' => $operator->id, 'state' => 'reported',
            'severity' => 'critical', 'description' => 'Screen is flickering and shutting down.',
            'occurred_at' => now(), 'recorded_at' => now(),
        ]);

        // Asset 3: Uncommissioned (Should trigger Gap Rule G2: Wasting warranty)
        $asset3 = Asset::create(['asset_category_id' => $ecg->id, 'name' => 'ECG Machine 03', 'serial_number' => 'SN-ECG-003', 'lifecycle_state' => 'received_crated']);

        WarrantyTerm::create([
            'asset_id' => $asset3->id, 'provider_name' => 'GE Healthcare', 'term_type' => 'warranty',
            'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(11), // Active warranty!
        ]);

        // Asset 4: Installed but waiting for commissioning
        $asset4 = Asset::create(['asset_category_id' => $xray->id, 'name' => 'Portable X-Ray 04', 'serial_number' => 'SN-XR-004', 'lifecycle_state' => 'installed']);
        CommissioningChecklist::create(['asset_id' => $asset4->id, 'item_name' => 'Electrical Safety', 'is_mandatory' => true, 'is_passed' => false, 'checked_by' => $engineer->id]);

        // Asset 5: Technically ready but unstaffed. The Ultrasound operator is
        // authorized but has no roster shift, so F09 shows the staffing blocker.
        $asset5 = Asset::create(['asset_category_id' => $ultrasound->id, 'name' => 'Portable Ultrasound 05', 'serial_number' => 'SN-US-005', 'lifecycle_state' => 'commissioned']);
        CommissioningChecklist::create(['asset_id' => $asset5->id, 'item_name' => 'Site Readiness', 'is_mandatory' => true, 'is_passed' => true, 'checked_by' => $engineer->id]);

        // 4. Setup Staffing & Roster (F05)
        // Biomedical engineer is authorized for all demo categories (needed for F14 scheduler).
        foreach ([$xray, $ultrasound, $ecg] as $category) {
            OperatorAuthorization::create([
                'user_id' => $engineer->id, 'asset_category_id' => $category->id,
                'valid_from' => now()->subMonths(6), 'valid_to' => now()->addMonths(6),
            ]);
        }

        // Operator is authorized and rostered for X-Ray
        OperatorAuthorization::create([
            'user_id' => $operator->id, 'asset_category_id' => $xray->id,
            'valid_from' => now()->subMonths(6), 'valid_to' => now()->addMonths(6),
        ]);

        // Keep the current shift valid while also covering today's full schedule.
        $currentShiftStart = now()->subHours(2)->min(now()->copy()->startOfDay()->setTime(8, 0));
        $currentShiftEnd = now()->addHours(6)->max(now()->copy()->startOfDay()->setTime(18, 0));
        RosterShift::create([
            'user_id' => $operator->id, 'start_time' => $currentShiftStart, 'end_time' => $currentShiftEnd,
        ]);

        // Historical shifts make the default 30-day availability report meaningful.
        for ($daysAgo = 31; $daysAgo >= 1; $daysAgo--) {
            $day = now()->subDays($daysAgo);
            RosterShift::create([
                'user_id' => $operator->id,
                'start_time' => $day->copy()->setTime(8, 0),
                'end_time' => $day->copy()->setTime(18, 0),
            ]);
        }

        // Engineer roster shifts (past + next 14 days) so F14 has real contention
        // (one engineer, multiple due PM tasks) while still producing a conflict-free schedule.
        for ($dayOffset = -2; $dayOffset <= 14; $dayOffset++) {
            $day = now()->copy()->addDays($dayOffset);
            RosterShift::create([
                'user_id' => $engineer->id,
                'start_time' => $day->copy()->setTime(8, 0),
                'end_time' => $day->copy()->setTime(12, 0),
            ]);
        }

        // Unrostered operator is authorized for Ultrasound, but has NO shift
        OperatorAuthorization::create([
            'user_id' => $unrosteredOperator->id, 'asset_category_id' => $ultrasound->id,
            'valid_from' => now()->subMonths(1), 'valid_to' => now()->addMonths(11),
        ]);

        // 5. Event history so F10/F11 have an operational and downtime record.
        $commissionedAt = now()->subMonths(2)->startOfDay();
        foreach ([$asset1, $asset2, $asset5] as $asset) {
            StatusEvent::create([
                'asset_id' => $asset->id,
                'previous_state' => 'installed',
                'next_state' => 'commissioned',
                'occurred_at' => $commissionedAt->copy(),
                'recorded_at' => $commissionedAt->copy(),
                'actor_id' => $engineer->id,
                'reason' => 'Commissioned during initial demo setup.',
            ]);
        }

        $plannedKey = (string) Str::uuid();
        $plannedStart = now()->subDays(2)->setTime(9, 0);
        $plannedEnd = $plannedStart->copy()->addHour();
        StatusEvent::create([
            'asset_id' => $asset1->id, 'previous_state' => null, 'next_state' => 'downtime_started',
            'occurred_at' => $plannedStart, 'recorded_at' => $plannedStart,
            'cause_type' => 'planned', 'downtime_action' => 'start', 'cause_key' => $plannedKey,
            'actor_id' => $engineer->id, 'reason' => 'Scheduled preventive maintenance.',
        ]);
        StatusEvent::create([
            'asset_id' => $asset1->id, 'previous_state' => 'downtime_started', 'next_state' => 'downtime_ended',
            'occurred_at' => $plannedEnd, 'recorded_at' => $plannedEnd,
            'cause_type' => 'planned', 'downtime_action' => 'end', 'cause_key' => $plannedKey,
            'actor_id' => $engineer->id, 'reason' => 'Preventive maintenance completed.',
        ]);

        $unplannedKey = (string) Str::uuid();
        $unplannedStart = now()->subDays(4)->setTime(14, 0);
        $unplannedEnd = $unplannedStart->copy()->addMinutes(90);
        StatusEvent::create([
            'asset_id' => $asset1->id, 'previous_state' => null, 'next_state' => 'downtime_started',
            'occurred_at' => $unplannedStart, 'recorded_at' => $unplannedStart,
            'cause_type' => 'unplanned', 'downtime_action' => 'start', 'cause_key' => $unplannedKey,
            'actor_id' => $engineer->id, 'reason' => 'Intermittent detector fault.',
        ]);
        StatusEvent::create([
            'asset_id' => $asset1->id, 'previous_state' => 'downtime_started', 'next_state' => 'downtime_ended',
            'occurred_at' => $unplannedEnd, 'recorded_at' => $unplannedEnd,
            'cause_type' => 'unplanned', 'downtime_action' => 'end', 'cause_key' => $unplannedKey,
            'actor_id' => $engineer->id, 'reason' => 'Detector connection reseated.',
        ]);

        $ultrasoundKey = (string) Str::uuid();
        $ultrasoundStart = now()->subDay()->setTime(11, 0);
        $ultrasoundEnd = $ultrasoundStart->copy()->addMinutes(90);
        StatusEvent::create([
            'asset_id' => $asset2->id, 'previous_state' => null, 'next_state' => 'downtime_started',
            'occurred_at' => $ultrasoundStart, 'recorded_at' => $ultrasoundStart,
            'cause_type' => 'unplanned', 'downtime_action' => 'start', 'cause_key' => $ultrasoundKey,
            'actor_id' => $engineer->id, 'reason' => 'Screen flickering and shutting down.',
        ]);
        StatusEvent::create([
            'asset_id' => $asset2->id, 'previous_state' => 'downtime_started', 'next_state' => 'downtime_ended',
            'occurred_at' => $ultrasoundEnd, 'recorded_at' => $ultrasoundEnd,
            'cause_type' => 'unplanned', 'downtime_action' => 'end', 'cause_key' => $ultrasoundKey,
            'actor_id' => $engineer->id, 'reason' => 'Temporary display workaround applied.',
        ]);

        // 6. Preventive-maintenance plans with interval versions (F12).
        $pm = app(PmService::class);

        // Due in ~10 days. A later interval change must not rewrite that date.
        $xrayPm = $pm->createPlan(
            $asset1, null, 'X-Ray preventive maintenance', 90,
            now()->subDays(100), now()->subDays(80), $engineer->id,
            'Initial 90-day interval.'
        );
        $pm->addVersion(
            $xrayPm, 60, now()->subDays(5), $engineer->id,
            'Interval shortened to 60 days; existing due date kept.'
        );

        // Comfortably scheduled six-month cycle.
        $pm->createPlan(
            $asset2, null, 'Ultrasound preventive maintenance', 180,
            now()->subDays(30), now()->subDays(30), $engineer->id,
            'Six-month interval.',
            90, 2
        );

        // Category-level plan with a past due date, so the overdue list is non-empty.
        $pm->createPlan(
            null, $ecg, 'ECG calibration PM', 30,
            now()->subDays(45), now()->subDays(45), $engineer->id,
            'Monthly calibration schedule for every ECG asset.',
            60, 4
        );

        // 6b. Calibration/safety records and deferral workflow (F13).
        // X-Ray 01 is calibrated, so its deferral can be approved.
        CalibrationRecord::create([
            'asset_id' => $asset1->id, 'check_type' => 'calibration',
            'checked_at' => now()->subDays(45), 'valid_until' => now()->addMonths(11),
            'result' => 'pass', 'notes' => 'Annual electrical safety and dose calibration.',
            'created_by' => $engineer->id,
        ]);

        // Ultrasound 02 has a failed safety check, so its pending deferral is blocked.
        CalibrationRecord::create([
            'asset_id' => $asset2->id, 'check_type' => 'safety',
            'checked_at' => now()->subDays(10), 'valid_until' => now()->addMonths(11),
            'result' => 'fail', 'notes' => 'Protective earth bond above limit; repair required.',
            'created_by' => $engineer->id,
        ]);

        // An approved deferral on the X-Ray plan: the original due date is kept
        // and the separate revised date is what the workflow treats as active.
        $xrayRequest = app(PmDeferralService::class)->request(
            $xrayPm,
            $engineer,
            $xrayPm->next_due_at->copy()->addDays(7),
            'Vendor service slot moved; the machine remains in clinical use.',
        );
        app(PmDeferralService::class)->approve(
            $xrayRequest,
            $supervisor,
            'Approved for one week; calibration is current.',
        );

        // A pending deferral on the Ultrasound plan. The failed safety record
        // blocks approval, so the queue shows the safety guard in action.
        $ultrasoundPm = PmPlan::query()
            ->where('asset_id', $asset2->id)
            ->where('name', 'Ultrasound preventive maintenance')
            ->firstOrFail();
        app(PmDeferralService::class)->request(
            $ultrasoundPm,
            $engineer,
            $ultrasoundPm->next_due_at->copy()->addDays(14),
            'Replacement probe is on order; a short extension is requested.',
        );

        // ECG category plan stays overdue with no deferral, so G5 is visible.

        // 7. Demo data for tickets, escalations, gap detection and corrective actions.
        // A breached critical ticket on the already-blocked ultrasound.
        Ticket::create([
            'asset_id' => $asset2->id, 'reported_by' => $operator->id, 'assigned_to' => $engineer->id,
            'state' => 'assigned', 'severity' => 'critical',
            'description' => 'Transducer array failed; image quality unusable.',
            'occurred_at' => now()->subDays(3), 'recorded_at' => now()->subDays(3),
        ]);
        // A second failure that has sat unassigned for two days (G3 + G9).
        Ticket::create([
            'asset_id' => $asset2->id, 'reported_by' => $operator->id,
            'state' => 'reported', 'severity' => 'major',
            'description' => 'Probe cable intermittently disconnects during scanning.',
            'occurred_at' => now()->subDays(2), 'recorded_at' => now()->subDays(2),
        ]);
        // A fresh triaged ticket waiting in the claim queue (F17).
        Ticket::create([
            'asset_id' => $asset4->id, 'reported_by' => $operator->id,
            'state' => 'triaged', 'severity' => 'minor',
            'description' => 'Display stand wobbles; cosmetic only.',
            'occurred_at' => now(), 'recorded_at' => now(),
        ]);

        $gapDetector = app(GapDetector::class);
        $gapDetector->scan();

        // Turn the repeated-failure finding into a tracked corrective action (F23).
        $repeated = GapFinding::query()->where('code', 'G9')->whereNull('resolved_at')->first();
        if ($repeated !== null) {
            $action = app(CorrectiveActionService::class)->createFromFinding(
                $repeated,
                $supervisor,
                $engineer,
                'Recurring ultrasound failures: display shutdown and probe disconnects.',
                'Aging display interconnect and probe cable strain.',
                'Replace the display harness and probe cable, then monitor for 30 days.',
            );
            app(CorrectiveActionService::class)->start($action, $supervisor);
        }

        // Another failure after the action opened, so the open G9 finding and the
        // corrective-action record can both be seen on the page.
        Ticket::create([
            'asset_id' => $asset2->id, 'reported_by' => $operator->id,
            'state' => 'reported', 'severity' => 'minor',
            'description' => 'Fan noise from the console after an extended scan.',
            'occurred_at' => now(), 'recorded_at' => now(),
        ]);
        $gapDetector->scan();

        // Breached clocks become escalation records for the supervisor (F19).
        app(EscalationService::class)->sweep();

        // 8. Add an expiring warranty to asset 1
        WarrantyTerm::create([
            'asset_id' => $asset1->id, 'provider_name' => 'Siemens', 'term_type' => 'amc',
            'start_date' => now()->subYear(), 'end_date' => now()->addDays(15), // Expiring in 15 days
        ]);

        // 9. Generate deduplicated in-app notifications for all demo roles (F27).
        app(ReminderService::class)->sweepAll();
    }
}
