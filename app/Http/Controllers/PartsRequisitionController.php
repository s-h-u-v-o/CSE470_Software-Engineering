<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDomainActions;
use App\Models\PartsRequisition;
use App\Models\Ticket;
use App\Models\User;
use App\Services\PartsRequisitionService;
use Illuminate\Http\Request;

/** F20: spare-parts requisition screen. Validates input and calls PartsRequisitionService. */
class PartsRequisitionController extends Controller
{
    use HandlesDomainActions;

    public function __construct(private PartsRequisitionService $parts)
    {
    }

    public function index()
    {
        return view('parts.index', [
            'open' => PartsRequisition::with(['ticket.asset', 'requester'])->where('status', 'requested')->orderBy('requested_at')->get(),
            'closed' => PartsRequisition::with(['ticket.asset', 'closer'])->where('status', '!=', 'requested')->latest('closed_at')->limit(25)->get(),
            'tickets' => Ticket::with(['asset', 'assignee'])->whereIn('state', ['assigned', 'awaiting_parts'])->orderBy('id')->get(),
            'users' => User::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'ticket_id' => 'required|integer|exists:tickets,id',
            'part_name' => 'required|string|max:255',
            'part_number' => 'nullable|string|max:100',
            'quantity' => 'required|integer|min:1|max:100000',
            'reason' => 'required|string|max:2000',
        ]);

        return $this->attempt(function () use ($request, $data) {
            $req = $this->parts->request(Ticket::findOrFail($data['ticket_id']), $this->actor($request),
                $data['part_name'], (int) $data['quantity'], $data['reason'], $data['part_number'] ?? null);

            return back()->with('success', "Requisition #{$req->id} raised; ticket #{$req->ticket_id} is awaiting parts.");
        });
    }

    public function receive(Request $request, PartsRequisition $requisition)
    {
        $data = $request->validate(['note' => 'nullable|string|max:2000']);

        return $this->attempt(fn () => $this->parts->receive($requisition, $this->actor($request), $data['note'] ?? null),
            "Requisition #{$requisition->id} received.");
    }

    public function cancel(Request $request, PartsRequisition $requisition)
    {
        $data = $request->validate(['reason' => 'required|string|max:2000']);

        return $this->attempt(fn () => $this->parts->cancel($requisition, $this->actor($request), $data['reason']),
            "Requisition #{$requisition->id} cancelled.");
    }
}
