<?php

namespace App\Http\Controllers;

use App\Exceptions\TicketWorkflowException;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Services\EscalationService;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/** F17 claim queue and F19 escalations. Validates input and calls the services. */
class EscalationController extends Controller
{
    public function index()
    {
        return view('escalations.index', [
            'claimable' => Ticket::with('asset')->where('state', 'triaged')->whereNull('assigned_to')->orderBy('id')->get(),
            'escalations' => TicketEscalation::with(['ticket.asset', 'acknowledger'])->latest('escalated_at')->latest('id')->get(),
            'users' => User::orderBy('name')->get(),
        ]);
    }

    public function claim(Request $request, Ticket $ticket, TicketService $tickets)
    {
        return $this->attempt(fn () => $tickets->claim($ticket, $this->actor($request)), "Ticket #{$ticket->id} claimed.");
    }

    public function acknowledge(Request $request, TicketEscalation $escalation, EscalationService $escalations)
    {
        $data = $request->validate(['note' => 'nullable|string|max:2000']);

        return $this->attempt(
            fn () => $escalations->acknowledge($escalation, $this->actor($request), $data['note'] ?? null),
            "Escalation #{$escalation->id} acknowledged."
        );
    }

    public function sweep(Request $request, EscalationService $escalations)
    {
        return $this->attempt(function () use ($request, $escalations) {
            Role::require($this->actor($request), 'run the escalation sweep', Role::SUPERVISOR, Role::ADMINISTRATOR);
            $count = count($escalations->sweep());

            return back()->with('success', "{$count} escalation(s) recorded.");
        });
    }

    /** Logged-in user; until login exists, local development may choose an "acting as" user. */
    private function actor(Request $request): User
    {
        if ($request->user()) {
            return $request->user();
        }
        abort_unless(app()->environment('local', 'testing'), 403, 'Authentication required.');

        return User::findOrFail($request->validate(['acting_user_id' => 'required|integer|exists:users,id'])['acting_user_id']);
    }

    private function attempt(callable $action, ?string $success = null)
    {
        try {
            $result = $action();

            return $result instanceof \Symfony\Component\HttpFoundation\Response ? $result : back()->with('success', $success);
        } catch (TicketWorkflowException|AuthorizationException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
