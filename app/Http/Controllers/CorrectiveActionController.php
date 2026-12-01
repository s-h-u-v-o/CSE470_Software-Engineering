<?php

namespace App\Http\Controllers;

use App\Models\CorrectiveAction;
use App\Models\GapFinding;
use App\Models\User;
use App\Services\CorrectiveActionService;
use App\Services\GapDetector;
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
        $supervisors = User::query()->where('role', Role::SUPERVISOR)->orderBy('name')->get();

        return view('corrective-actions.index', compact('findings', 'actions', 'engineers', 'supervisors'));
    }

    public function scan(GapDetector $detector)
    {
        $detector->scan();

        return redirect()->route('corrective-actions.index')->with('success', 'Gap scan completed.');
    }

    public function store(Request $request, CorrectiveActionService $service)
    {
        $data = $request->validate([
            'finding_id' => 'required|integer|exists:gap_findings,id',
            'acting_user_id' => 'required|integer|exists:users,id',
            'owner_id' => 'required|integer|exists:users,id',
            'problem_statement' => 'required|string|min:5|max:5000',
            'root_cause' => 'nullable|string|max:5000',
            'planned_response' => 'required|string|min:5|max:5000',
        ]);

        $service->createFromFinding(
            GapFinding::findOrFail($data['finding_id']),
            User::findOrFail($data['acting_user_id']),
            User::findOrFail($data['owner_id']),
            $data['problem_statement'],
            $data['root_cause'] ?? null,
            $data['planned_response'],
        );

        return redirect()->route('corrective-actions.index')->with('success', 'Corrective action created and assigned.');
    }

    public function start(Request $request, CorrectiveAction $correctiveAction, CorrectiveActionService $service)
    {
        $data = $request->validate([
            'acting_user_id' => 'required|integer|exists:users,id',
        ]);

        $service->start($correctiveAction, User::findOrFail($data['acting_user_id']));

        return redirect()->route('corrective-actions.index')->with('success', 'Corrective action started.');
    }

    public function complete(Request $request, CorrectiveAction $correctiveAction, CorrectiveActionService $service)
    {
        $data = $request->validate([
            'acting_user_id' => 'required|integer|exists:users,id',
            'outcome' => 'required|string|min:3|max:5000',
        ]);

        $service->complete($correctiveAction, User::findOrFail($data['acting_user_id']), $data['outcome']);

        return redirect()->route('corrective-actions.index')->with('success', 'Corrective action completed.');
    }
}
