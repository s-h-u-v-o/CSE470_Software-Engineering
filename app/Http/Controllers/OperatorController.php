<?php

namespace App\Http\Controllers;

use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\User;
use App\Services\OperatorService;
use App\Support\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class OperatorController extends Controller
{
    /**
     * Display the operator registry and roster.
     */
    public function index(Request $request): View
    {
        $operators = User::with(['authorizations.assetCategory', 'shifts'])
            ->orderBy('name')
            ->get();
        $categories = AssetCategory::query()->orderBy('name')->get();
        $canManage = $request->user() instanceof User
            && Role::is($request->user(), ...OperatorService::MANAGE_ROLES);

        return view('operators.index', compact('operators', 'categories', 'canManage'));
    }

    public function storeAuthorization(Request $request, OperatorService $service): RedirectResponse
    {
        $actor = $this->actor($request);
        Role::require($actor, 'manage operator authorizations', ...OperatorService::MANAGE_ROLES);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'asset_category_id' => ['required', 'integer', 'exists:asset_categories,id'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['required', 'date', 'after_or_equal:valid_from'],
        ]);

        $service->grantAuthorization(
            $actor,
            User::findOrFail($data['user_id']),
            AssetCategory::findOrFail($data['asset_category_id']),
            Carbon::parse($data['valid_from']),
            Carbon::parse($data['valid_to']),
        );

        return redirect()->route('operators.index')->with('success', 'Operator authorization granted.');
    }

    public function destroyAuthorization(
        Request $request,
        OperatorAuthorization $authorization,
        OperatorService $service,
    ): RedirectResponse {
        $actor = $this->actor($request);
        $service->revokeAuthorization($actor, $authorization);

        return redirect()->route('operators.index')->with('success', 'Operator authorization revoked.');
    }

    public function storeShift(Request $request, OperatorService $service): RedirectResponse
    {
        $actor = $this->actor($request);
        Role::require($actor, 'manage roster shifts', ...OperatorService::MANAGE_ROLES);

        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'start_time' => ['required', 'date'],
            'end_time' => ['required', 'date', 'after:start_time'],
        ]);

        $service->addShift(
            $actor,
            User::findOrFail($data['user_id']),
            Carbon::parse($data['start_time']),
            Carbon::parse($data['end_time']),
        );

        return redirect()->route('operators.index')->with('success', 'Roster shift scheduled.');
    }

    public function destroyShift(
        Request $request,
        RosterShift $shift,
        OperatorService $service,
    ): RedirectResponse {
        $actor = $this->actor($request);
        $service->removeShift($actor, $shift);

        return redirect()->route('operators.index')->with('success', 'Roster shift removed.');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');

        return $actor;
    }
}
