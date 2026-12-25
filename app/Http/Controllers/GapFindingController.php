<?php

namespace App\Http\Controllers;

use App\Models\GapFinding;
use App\Models\User;
use App\Services\GapDetector;
use App\Support\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GapFindingController extends Controller
{
    public function index(Request $request, GapDetector $detector): View
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:open,resolved,all'],
        ]);
        $status = $filters['status'] ?? 'open';

        $findings = GapFinding::query()
            ->when($status === 'open', fn ($query) => $query->whereNull('resolved_at'))
            ->when($status === 'resolved', fn ($query) => $query->whereNotNull('resolved_at'))
            ->orderByRaw('resolved_at IS NOT NULL')
            ->orderByDesc('last_seen_at')
            ->paginate(50)
            ->withQueryString();

        return view('findings.index', [
            'findings' => $findings,
            'status' => $status,
            'enabledCodes' => $detector->enabledCodes(),
            'notEnabled' => [],
        ]);
    }

    public function scan(Request $request, GapDetector $detector): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require($actor, 'run gap scans', Role::SUPERVISOR, Role::ADMINISTRATOR);

        $detector->scan();

        return redirect()->route('findings.index')->with('success', 'Gap scan completed.');
    }
}
