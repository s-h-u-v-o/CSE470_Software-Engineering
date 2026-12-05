<?php

namespace Database\Seeders;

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

        // 4. Setup Staffing & Roster (F05)
        // Operator is authorized and rostered for X-Ray
        OperatorAuthorization::create([
            'user_id' => $operator->id, 'asset_category_id' => $xray->id,
            'valid_from' => now()->subMonths(6), 'valid_to' => now()->addMonths(6),
        ]);
        RosterShift::create([
            'user_id' => $operator->id, 'start_time' => now()->subHours(2), 'end_time' => now()->addHours(6),
        ]);

        // Unrostered operator is authorized for Ultrasound, but has NO shift
        OperatorAuthorization::create([
            'user_id' => $unrosteredOperator->id, 'asset_category_id' => $ultrasound->id,
            'valid_from' => now()->subMonths(1), 'valid_to' => now()->addMonths(11),
        ]);

        // 5. Add an expiring warranty to asset 1
        WarrantyTerm::create([
            'asset_id' => $asset1->id, 'provider_name' => 'Siemens', 'term_type' => 'amc',
            'start_date' => now()->subYear(), 'end_date' => now()->addDays(15), // Expiring in 15 days
        ]);
    }
}
