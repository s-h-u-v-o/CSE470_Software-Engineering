<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDomainActions;
use App\Models\Asset;
use App\Models\Ticket;
use App\Models\TicketRepairCloseout;
use App\Models\User;
use App\Services\SlaEngine;
use App\Services\TicketActions;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    use HandlesDomainActions;

    public function index(SlaEngine $slaEngine)
    {
        $tickets = Ticket::with(['asset', 'assignee'])->latest()->get();
        $assets = Asset::where('lifecycle_state', 'commissioned')->get(); 
        $sla = $tickets->mapWithKeys(fn (Ticket $ticket) => [$ticket->id => $slaEngine->evaluate($ticket)])->all();
        return view('tickets.index', compact('tickets', 'assets', 'sla'));
    }

    public function store(Request $request, TicketService $service)
    {
        $data = $request->validate([
            'asset_id' => 'required|exists:assets,id',
            'description' => 'required|string',
            'severity' => 'nullable|in:critical,major,minor'
        ]);

        try {
            // Fetch the actual models required by the service
            $asset = Asset::findOrFail($data['asset_id']);
            $actor = $this->actor($request);

            // Call Member C's exact method
            $service->report($asset, $actor, $data['description'], $data['severity'] ?? null);
            
            return redirect()->route('tickets.index')->with('success', 'Ticket reported successfully.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function show(Request $request, Ticket $ticket, SlaEngine $slaEngine, TicketService $service, TicketActions $actions)
    {
        $ticket->load([
            'asset', 'reporter', 'assignee', 'events.actor',
            'slaPauses.pausedBy', 'slaPauses.resumedBy', 'repairCloseouts.repairer',
        ]);
        $sla = $slaEngine->evaluate($ticket);

        return view('tickets.show', [
            'ticket' => $ticket,
            'sla' => $sla,
            'actions' => $actions->availableTo($this->actor($request), $ticket, $sla),
            'blocks' => $service->blocksReadiness($ticket),
            'engineers' => User::where('role', Role::ENGINEER)->orderBy('name')->get(),
            'pauseReasons' => SlaEngine::PAUSE_REASONS,
            'closeoutChecks' => TicketRepairCloseout::REQUIRED_CHECKS,
        ]);
    }

    /** A supervisor gives a triaged ticket to an engineer. Engineers use the claim button instead. */
    public function assign(Request $request, Ticket $ticket, TicketService $service)
    {
        $data = $request->validate(['engineer_id' => 'required|integer|exists:users,id']);

        return $this->attempt(
            fn () => $service->assign($ticket, $this->actor($request), User::findOrFail($data['engineer_id'])),
            'Engineer assigned.'
        );
    }

    /** Every step after assignment. The service decides who may do it and from which state. */
    public function transition(Request $request, Ticket $ticket, TicketService $service)
    {
        $data = $request->validate([
            'action' => 'required|in:await_parts,await_vendor,resume_work,repaired,verify_pass,verify_fail,close',
            'reason' => 'nullable|string|max:2000',
            'checklist' => 'exclude_unless:action,repaired|required|array:repair_completed,functional_test_passed,safety_checks_passed,work_area_restored',
            'checklist.repair_completed' => 'exclude_unless:action,repaired|required|accepted',
            'checklist.functional_test_passed' => 'exclude_unless:action,repaired|required|accepted',
            'checklist.safety_checks_passed' => 'exclude_unless:action,repaired|required|accepted',
            'checklist.work_area_restored' => 'exclude_unless:action,repaired|required|accepted',
        ]);
        $reason = $data['reason'] ?? null;

        return $this->attempt(function () use ($request, $ticket, $service, $data, $reason) {
            $actor = $this->actor($request);
            match ($data['action']) {
                'await_parts' => $service->awaitParts($ticket, $actor, (string) $reason),
                'await_vendor' => $service->awaitVendor($ticket, $actor, (string) $reason),
                'resume_work' => $service->resumeWork($ticket, $actor, $reason),
                'repaired' => $service->markRepaired(
                    $ticket,
                    $actor,
                    array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), true),
                    $reason
                ),
                'verify_pass' => $service->verify($ticket, $actor, true, $reason),
                'verify_fail' => $service->verify($ticket, $actor, false, $reason),
                'close' => $service->close($ticket, $actor, $reason),
            };
        }, 'Ticket updated.');
    }

    public function pauseSla(Request $request, Ticket $ticket, SlaEngine $slaEngine)
    {
        $data = $request->validate([
            'reason_code' => 'required|in:'.implode(',', array_keys(SlaEngine::PAUSE_REASONS)),
            'note' => 'nullable|string|max:2000',
        ]);

        return $this->attempt(
            fn () => $slaEngine->pause($ticket, $this->actor($request), $data['reason_code'], $data['note'] ?? null),
            'SLA clock paused.'
        );
    }

    public function resumeSla(Request $request, Ticket $ticket, SlaEngine $slaEngine)
    {
        $data = $request->validate(['note' => 'nullable|string|max:2000']);

        return $this->attempt(
            fn () => $slaEngine->resume($ticket, $this->actor($request), $data['note'] ?? null),
            'SLA clock resumed.'
        );
    }

    public function triage(Request $request, Ticket $ticket, TicketService $service)
    {
        $request->validate(['severity' => 'required|in:critical,major,minor']);
        
        try {
            $actor = $this->actor($request);
            $service->triage($ticket, $actor, $request->severity, $request->note);
            
            return back()->with('success', 'Ticket triaged successfully.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function reclassify(Request $request, Ticket $ticket, TicketService $service)
    {
        $request->validate([
            'severity' => 'required|in:critical,major,minor',
            'reason' => 'required|string'
        ]);

        try {
            $actor = $this->actor($request);
            $service->reclassify($ticket, $actor, $request->severity, $request->reason);
            
            return back()->with('success', 'Severity reclassified successfully.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}