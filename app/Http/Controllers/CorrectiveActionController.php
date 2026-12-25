<?php

namespace App\Http\Controllers;

use App\Models\CorrectiveAction;
use App\Models\GapFinding;
use App\Models\User;
use App\Services\CorrectiveActionService;
use App\Support\Role;
use Illuminate\Http\Request;

class CorrectiveActionController extends Controller
{
    public function index()
    {
        $findings = GapFinding::query()
            ->where('code', 'G9')
            ->whereNull('resolved_at')
            ->orderBy('first_detected_at')
            ->get();
        $actions = CorrectiveAction::query()
            ->with(['asset', 'creator', 'owner', 'tickets'])
            ->latest()
            ->get();
        $engineers = User::query()->where('role', Role::ENGINEER)->orderBy('name')->get();

        return view('corrective-actions.index', compact('findings', 'actions', 'engineers'));
    }

    public function store(Request $request, CorrectiveActionService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'finding_id' => 'required|integer|exists:gap_findings,id',
            'owner_id' => 'required|integer|exists:users,id',
            'problem_statement' => 'required|string|min:5|max:5000',
            'root_cause' => 'nullable|string|max:5000',
            'planned_response' => 'required|string|min:5|max:5000',
        ]);

        $service->createFromFinding(
            GapFinding::findOrFail($data['finding_id']),
            $actor,
            User::findOrFail($data['owner_id']),
            $data['problem_statement'],
            $data['root_cause'] ?? null,
            $data['planned_response'],
        );

        return redirect()->route('corrective-actions.index')->with('success', 'Corrective action created and assigned.');
    }

    public function start(Request $request, CorrectiveAction $correctiveAction, CorrectiveActionService $service)
    {
        $actor = $this->actor($request);

        $service->start($correctiveAction, $actor);

        return redirect()->route('corrective-actions.index')->with('success', 'Corrective action started.');
    }

    public function complete(Request $request, CorrectiveAction $correctiveAction, CorrectiveActionService $service)
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'outcome' => 'required|string|min:3|max:5000',
        ]);

        $service->complete($correctiveAction, $actor, $data['outcome']);

        return redirect()->route('corrective-actions.index')->with('success', 'Corrective action completed.');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');

        return $actor;
    }
}
