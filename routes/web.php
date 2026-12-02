<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\ReceivingController;
use App\Http\Controllers\OperatorController;
use App\Http\Controllers\TicketController;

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

// --- Operator / Staffing Routes (F05) ---
Route::get('/operators', [OperatorController::class, 'index'])->name('operators.index');

// --- Ticket Routes (F16, F18) ---
Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
Route::post('/tickets/{ticket}/triage', [TicketController::class, 'triage'])->name('tickets.triage');
Route::post('/tickets/{ticket}/reclassify', [TicketController::class, 'reclassify'])->name('tickets.reclassify');

// --- Claims & Escalations (F17, F19) ---
Route::get('/escalations', [App\Http\Controllers\EscalationController::class, 'index'])->name('escalations.index');
Route::post('/escalations/sweep', [App\Http\Controllers\EscalationController::class, 'sweep'])->name('escalations.sweep');
Route::post('/escalations/{escalation}/acknowledge', [App\Http\Controllers\EscalationController::class, 'acknowledge'])->name('escalations.acknowledge');
Route::post('/tickets/{ticket}/claim', [App\Http\Controllers\EscalationController::class, 'claim'])->name('tickets.claim');
