<?php

<<<<<<< HEAD
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\ReceivingController;
use App\Http\Controllers\OperatorController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\CorrectiveActionController;
=======
use App\Http\Controllers\AssetController;
use App\Http\Controllers\CorrectiveActionController;
use App\Http\Controllers\EscalationController;
use App\Http\Controllers\OperatorController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\ReceivingController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;
>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))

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

// --- Receiving Routes (F02) ---
Route::get('/receiving/create', [ReceivingController::class, 'create'])->name('receiving.create');
Route::post('/receiving', [ReceivingController::class, 'store'])->name('receiving.store');

<<<<<<< HEAD
// --- Operator / Staffing Routes (F05) ---
Route::get('/operators', [OperatorController::class, 'index'])->name('operators.index');
=======
// --- Operator / Staffing Routes (F05, F09) ---
Route::get('/operators', [OperatorController::class, 'index'])->name('operators.index');
Route::get('/readiness', [ReadinessController::class, 'index'])->name('readiness.dashboard');

// --- Availability Report (F11) ---
Route::get('/reports/availability', [ReportController::class, 'availability'])->name('reports.availability');
>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))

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
<<<<<<< HEAD
Route::get('/escalations', [App\Http\Controllers\EscalationController::class, 'index'])->name('escalations.index');
Route::post('/escalations/sweep', [App\Http\Controllers\EscalationController::class, 'sweep'])->name('escalations.sweep');
Route::post('/escalations/{escalation}/acknowledge', [App\Http\Controllers\EscalationController::class, 'acknowledge'])->name('escalations.acknowledge');
Route::post('/tickets/{ticket}/claim', [App\Http\Controllers\EscalationController::class, 'claim'])->name('tickets.claim');
=======
Route::get('/escalations', [EscalationController::class, 'index'])->name('escalations.index');
Route::post('/escalations/sweep', [EscalationController::class, 'sweep'])->name('escalations.sweep');
Route::post('/escalations/{escalation}/acknowledge', [EscalationController::class, 'acknowledge'])->name('escalations.acknowledge');
Route::post('/tickets/{ticket}/claim', [EscalationController::class, 'claim'])->name('tickets.claim');
>>>>>>> 50691a4 (feat: add staffing readiness and availability reporting (F09, F11))
