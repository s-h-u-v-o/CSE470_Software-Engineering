<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\User;
use App\Services\WarrantyService;
use App\Support\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * F04: Warranty and AMC tracker page.
 */
class WarrantyController extends Controller
{
    public function index(Request $request, WarrantyService $service): View
    {
        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
        ]);
        $days = (int) ($validated['days'] ?? 30);

        $expiring = $service->getExpiringTerms($days);
        $uncommissioned = $service->getWarrantyOnUncommissionedAssets();
        $expired = $service->getExpiredTerms();
        $terms = $service->getAllTerms();
        $assets = Asset::query()->with('category')->orderBy('name')->get();
        $canManage = $request->user() instanceof User
            && Role::is($request->user(), ...WarrantyService::MANAGE_ROLES);

        return view('warranties.index', compact(
            'days', 'expiring', 'uncommissioned', 'expired', 'terms', 'assets', 'canManage',
        ));
    }

    public function store(Request $request, WarrantyService $service): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');
        Role::require($actor, 'manage warranty and AMC terms', ...WarrantyService::MANAGE_ROLES);

        $data = $request->validate([
            'asset_id' => ['required', 'integer', 'exists:assets,id'],
            'provider_name' => ['required', 'string', 'max:255'],
            'term_type' => ['required', 'in:warranty,amc'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ]);

        $service->createTerm($actor, Asset::findOrFail($data['asset_id']), $data);

        return redirect()->route('warranties.index')->with('success', 'Warranty/AMC term added.');
    }
}
