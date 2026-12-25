<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditChainService;
use App\Support\Role;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function index(Request $request, AuditChainService $audit): View
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require(
            $actor,
            'view audit records',
            Role::AUDITOR,
            Role::SUPERVISOR,
            Role::ADMINISTRATOR
        );

        $entries = AuditEntry::query()
            ->with('actor')
            ->orderByDesc('sequence')
            ->paginate(50)
            ->withQueryString();

        return view('audit.index', [
            'entries' => $entries,
            'verification' => $request->boolean('verify') ? $audit->verify() : null,
        ]);
    }
}
