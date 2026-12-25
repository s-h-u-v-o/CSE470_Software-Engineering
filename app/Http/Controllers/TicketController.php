<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function index()
    {
        $tickets = Ticket::with(['asset', 'assignee'])->latest()->get();
        $assets = Asset::where('lifecycle_state', 'commissioned')->get(); 
        $sla = []; 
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

    public function show(Ticket $ticket)
    {
        return view('tickets.show', compact('ticket'));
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

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');

        return $actor;
    }
}