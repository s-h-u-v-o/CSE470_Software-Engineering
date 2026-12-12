<?php

namespace Database\Seeders;

<<<<<<< HEAD
use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\AssetCategory;
use App\Models\Asset;
use App\Models\CommissioningChecklist;
use App\Models\WarrantyTerm;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\Ticket;
use App\Support\Role;
use Illuminate\Support\Facades\Hash;
=======
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CommissioningChecklist;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\StatusEvent;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WarrantyTerm;
use App\Support\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create Users (with roles from Member C's migration)
        $admin = User::create(['name' => 'Admin User', 'email' => 'admin@biomedops.com', 'password' => Hash::make('password'), 'role' => 'admin']);
        $engineer = User::create(['name' => 'Biomed Engineer', 'email' => 'engineer@biomedops.com', 'password' => Hash::make('password'), 'role' => Role::ENGINEER]);
        $supervisor = User::create(['name' => 'Supervisor', 'email' => 'supervisor@biomedops.com', 'password' => Hash::make('password'), 'role' => 'supervisor']);
        $operator = User::create(['name' => 'X-Ray Operator', 'email' => 'operator@biomedops.com', 'password' => Hash::make('password'), 'role' => 'dept_user']);
        $unrosteredOperator = User::create(['name' => 'Unrostered Op', 'email' => 'unrostered@biomedops.com', 'password' => Hash::make('password'), 'role' => 'dept_user']);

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
<<<<<<< HEAD
        
=======

>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))
        Ticket::create([
            'asset_id' => $asset2->id, 'reported_by' => $operator->id, 'state' => 'reported',
            'severity' => 'critical', 'description' => 'Screen is flickering and shutting down.',
            'occurred_at' => now(), 'recorded_at' => now(),
        ]);

        // Asset 3: Uncommissioned (Should trigger Gap Rule G2: Wasting warranty)
        $asset3 = Asset::create(['asset_category_id' => $ecg->id, 'name' => 'ECG Machine 03', 'serial_number' => 'SN-ECG-003', 'lifecycle_state' => 'received_crated']);
<<<<<<< HEAD
        
=======

>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))
        WarrantyTerm::create([
            'asset_id' => $asset3->id, 'provider_name' => 'GE Healthcare', 'term_type' => 'warranty',
            'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(11), // Active warranty!
        ]);

        // Asset 4: Installed but waiting for commissioning
        $asset4 = Asset::create(['asset_category_id' => $xray->id, 'name' => 'Portable X-Ray 04', 'serial_number' => 'SN-XR-004', 'lifecycle_state' => 'installed']);
        CommissioningChecklist::create(['asset_id' => $asset4->id, 'item_name' => 'Electrical Safety', 'is_mandatory' => true, 'is_passed' => false, 'checked_by' => $engineer->id]);

<<<<<<< HEAD
=======
        // Asset 5: Technically ready but unstaffed. The Ultrasound operator is
        // authorized but has no roster shift, so F09 shows the staffing blocker.
        $asset5 = Asset::create(['asset_category_id' => $ultrasound->id, 'name' => 'Portable Ultrasound 05', 'serial_number' => 'SN-US-005', 'lifecycle_state' => 'commissioned']);
        CommissioningChecklist::create(['asset_id' => $asset5->id, 'item_name' => 'Site Readiness', 'is_mandatory' => true, 'is_passed' => true, 'checked_by' => $engineer->id]);

>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))
        // 4. Setup Staffing & Roster (F05)
        // Operator is authorized and rostered for X-Ray
        OperatorAuthorization::create([
            'user_id' => $operator->id, 'asset_category_id' => $xray->id,
            'valid_from' => now()->subMonths(6), 'valid_to' => now()->addMonths(6),
        ]);
<<<<<<< HEAD
        RosterShift::create([
            'user_id' => $operator->id, 'start_time' => now()->subHours(2), 'end_time' => now()->addHours(6),
        ]);

=======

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

>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))
        // Unrostered operator is authorized for Ultrasound, but has NO shift
        OperatorAuthorization::create([
            'user_id' => $unrosteredOperator->id, 'asset_category_id' => $ultrasound->id,
            'valid_from' => now()->subMonths(1), 'valid_to' => now()->addMonths(11),
        ]);

<<<<<<< HEAD
        // 5. Add an expiring warranty to asset 1
=======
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

        // 6. Add an expiring warranty to asset 1
>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))
        WarrantyTerm::create([
            'asset_id' => $asset1->id, 'provider_name' => 'Siemens', 'term_type' => 'amc',
            'start_date' => now()->subYear(), 'end_date' => now()->addDays(15), // Expiring in 15 days
        ]);
    }
}
