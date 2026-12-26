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
    private const SWEEP_ROLES = [Role::SUPERVISOR, Role::ADMINISTRATOR];

    public function index(Request $request, EscalationService $escalations)
    {
        $user = $this->actor($request);

        return view('escalations.index', [
            'claimable' => Ticket::with('asset')->where('state', 'triaged')->whereNull('assigned_to')->orderBy('id')->get(),
            'escalations' => TicketEscalation::with(['ticket.asset', 'acknowledger'])->latest('escalated_at')->latest('id')->get(),
            // Which buttons to show. The services check again when a button is used.
            'canClaim' => Role::is($user, Role::ENGINEER),
            'canSweep' => Role::is($user, ...self::SWEEP_ROLES),
            'canAcknowledge' => fn (TicketEscalation $escalation) => $escalations->canAcknowledge($user, $escalation),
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
            Role::require($this->actor($request), 'run the escalation sweep', ...self::SWEEP_ROLES);
            $count = count($escalations->sweep());

            return back()->with('success', "{$count} escalation(s) recorded.");
        });
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');

        return $actor;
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
