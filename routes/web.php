<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\CorrectiveActionController;
use App\Http\Controllers\EscalationController;
use App\Http\Controllers\OperatorController;
use App\Http\Controllers\PmController;
use App\Http\Controllers\PmDeferralController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\ReceivingController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\CustodyTransferController;
use App\Http\Controllers\ExpectedEquipmentController;

// --- Redirects ---
Route::get('/', function () {
    return redirect('/assets');
});

// --- Asset Routes (F01, F03) ---
Route::get('/assets', [AssetController::class, 'index'])->name('assets.index');
Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show');
Route::post('/assets/{asset}/transition', [AssetController::class, 'transition'])->name('assets.transition');
Route::post('/assets/{asset}/checklist', [AssetController::class, 'addChecklistItem'])->name('assets.checklist.add');
Route::post('/assets/{asset}/checklist/{checklist}/toggle', [AssetController::class, 'toggleChecklistItem'])->name('assets.checklist.toggle');

// --- Readiness holds and downtime events (F08, F10) ---
Route::post('/assets/{asset}/holds', [AssetController::class, 'createHold'])->name('assets.holds.create');
Route::post('/assets/{asset}/holds/{hold}/release', [AssetController::class, 'releaseHold'])->name('assets.holds.release');
Route::post('/assets/{asset}/downtime', [AssetController::class, 'startDowntime'])->name('assets.downtime.start');
Route::post('/assets/{asset}/downtime/{event}/end', [AssetController::class, 'endDowntime'])->name('assets.downtime.end');

// --- Receiving Routes (F02) ---
Route::get('/receiving/create', [ReceivingController::class, 'create'])->name('receiving.create');
Route::post('/receiving', [ReceivingController::class, 'store'])->name('receiving.store');

// --- Operator / Staffing Routes (F05, F09) ---
Route::get('/operators', [OperatorController::class, 'index'])->name('operators.index');
Route::get('/readiness', [ReadinessController::class, 'index'])->name('readiness.dashboard');

// --- Availability Report (F11) ---
Route::get('/reports/availability', [ReportController::class, 'availability'])->name('reports.availability');

// --- Preventive Maintenance Plans (F12) ---
Route::get('/pm/plans', [PmController::class, 'index'])->name('pm.plans');
Route::post('/pm/plans', [PmController::class, 'store'])->name('pm.plans.store');
Route::post('/pm/plans/{pmPlan}/versions', [PmController::class, 'storeVersion'])->name('pm.plans.versions.store');
Route::post('/pm/plans/{pmPlan}/complete', [PmController::class, 'complete'])->name('pm.plans.complete');

// --- PM Deferrals (F13) ---
Route::post('/pm/plans/{pmPlan}/deferrals', [PmDeferralController::class, 'store'])->name('pm.deferrals.store');
Route::post('/pm/deferrals/{pmDeferral}/approve', [PmDeferralController::class, 'approve'])->name('pm.deferrals.approve');
Route::post('/pm/deferrals/{pmDeferral}/reject', [PmDeferralController::class, 'reject'])->name('pm.deferrals.reject');

// --- Corrective Actions (F23) ---
Route::get('/corrective-actions', [CorrectiveActionController::class, 'index'])->name('corrective-actions.index');
Route::post('/corrective-actions/scan', [CorrectiveActionController::class, 'scan'])->name('corrective-actions.scan');
Route::post('/corrective-actions', [CorrectiveActionController::class, 'store'])->name('corrective-actions.store');
Route::post('/corrective-actions/{correctiveAction}/start', [CorrectiveActionController::class, 'start'])->name('corrective-actions.start');
Route::post('/corrective-actions/{correctiveAction}/complete', [CorrectiveActionController::class, 'complete'])->name('corrective-actions.complete');

// --- Ticket Routes (F16, F18) ---
Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
Route::post('/tickets/{ticket}/triage', [TicketController::class, 'triage'])->name('tickets.triage');
Route::post('/tickets/{ticket}/reclassify', [TicketController::class, 'reclassify'])->name('tickets.reclassify');

// --- Claims & Escalations (F17, F19) ---
Route::get('/escalations', [EscalationController::class, 'index'])->name('escalations.index');
Route::post('/escalations/sweep', [EscalationController::class, 'sweep'])->name('escalations.sweep');
Route::post('/escalations/{escalation}/acknowledge', [EscalationController::class, 'acknowledge'])->name('escalations.acknowledge');
Route::post('/tickets/{ticket}/claim', [EscalationController::class, 'claim'])->name('tickets.claim');

// --- PM Slot Booking (F15) ---
Route::get('/pm/bookings', [App\Http\Controllers\PmBookingController::class, 'index'])->name('pm.bookings');
Route::post('/pm/bookings', [App\Http\Controllers\PmBookingController::class, 'store'])->name('pm.bookings.store');
Route::post('/pm/bookings/{booking}/reschedule', [App\Http\Controllers\PmBookingController::class, 'reschedule'])->name('pm.bookings.reschedule');
Route::post('/pm/bookings/{booking}/cancel', [App\Http\Controllers\PmBookingController::class, 'cancel'])->name('pm.bookings.cancel');

// --- Spare-Parts Requisitions (F20) ---
Route::get('/parts', [App\Http\Controllers\PartsRequisitionController::class, 'index'])->name('parts.index');
Route::post('/parts', [App\Http\Controllers\PartsRequisitionController::class, 'store'])->name('parts.store');
Route::post('/parts/{requisition}/receive', [App\Http\Controllers\PartsRequisitionController::class, 'receive'])->name('parts.receive');
Route::post('/parts/{requisition}/cancel', [App\Http\Controllers\PartsRequisitionController::class, 'cancel'])->name('parts.cancel');

// --- Vendor Service Log and Scorecard (F21) ---
Route::get('/vendors', [App\Http\Controllers\VendorController::class, 'index'])->name('vendors.index');
Route::post('/vendors', [App\Http\Controllers\VendorController::class, 'storeVendor'])->name('vendors.store');
Route::post('/vendors/visits', [App\Http\Controllers\VendorController::class, 'storeVisit'])->name('vendors.visits.store');
Route::post('/vendors/visits/{visit}/arrival', [App\Http\Controllers\VendorController::class, 'arrival'])->name('vendors.visits.arrival');
Route::post('/vendors/visits/{visit}/outcome', [App\Http\Controllers\VendorController::class, 'outcome'])->name('vendors.visits.outcome');

// --- Expected-equipment list gap report (F06) ---
Route::get('/expected-equipment', [ExpectedEquipmentController::class, 'index'])->name('expected-equipment.index');
Route::post('/expected-equipment', [ExpectedEquipmentController::class, 'store'])->name('expected-equipment.store');
Route::put('/expected-equipment/{expectedEquipment}', [ExpectedEquipmentController::class, 'update'])->name('expected-equipment.update');
Route::delete('/expected-equipment/{expectedEquipment}', [ExpectedEquipmentController::class, 'destroy'])->name('expected-equipment.destroy');

// --- Custody transfers with two-person handover (F07) ---
Route::get('/custody-transfers', [CustodyTransferController::class, 'index'])->name('custody-transfers.index');
Route::post('/custody-transfers', [CustodyTransferController::class, 'store'])->name('custody-transfers.store');
Route::post('/custody-transfers/{custodyTransfer}/sender-confirm', [CustodyTransferController::class, 'confirmSender'])->name('custody-transfers.sender-confirm');
Route::post('/custody-transfers/{custodyTransfer}/receiver-confirm', [CustodyTransferController::class, 'confirmReceiver'])->name('custody-transfers.receiver-confirm');