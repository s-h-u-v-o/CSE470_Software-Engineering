<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDomainActions;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorServiceLog;
use App\Services\VendorService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** F21: vendor service log and scorecard screen. Validates input and calls VendorService. */
class VendorController extends Controller
{
    use HandlesDomainActions;

    public function __construct(private VendorService $vendors)
    {
    }

    public function index()
    {
        return view('vendors.index', [
            'scorecard' => $this->vendors->scorecard(),
            'vendors' => Vendor::where('is_active', true)->orderBy('name')->get(),
            'openVisits' => VendorServiceLog::with(['vendor', 'ticket'])->where('outcome', 'pending')->orderBy('called_at')->get(),
            'recentVisits' => VendorServiceLog::with(['vendor', 'ticket'])->where('outcome', '!=', 'pending')->latest('closed_at')->limit(25)->get(),
            'tickets' => Ticket::with('asset')->where('state', '!=', 'closed')->orderByDesc('id')->get(),
            'users' => User::orderBy('name')->get(),
        ]);
    }

    public function storeVendor(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'contact' => 'nullable|string|max:255']);

        return $this->attempt(fn () => $this->vendors->createVendor($this->actor($request), $data['name'], $data['contact'] ?? null),
            'Vendor added.');
    }

    public function storeVisit(Request $request)
    {
        $data = $request->validate([
            'vendor_id' => 'required|integer|exists:vendors,id',
            'ticket_id' => 'nullable|integer|exists:tickets,id',
            'called_at' => 'required|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        return $this->attempt(fn () => $this->vendors->logCall(Vendor::findOrFail($data['vendor_id']), $this->actor($request),
            Carbon::parse($data['called_at']), !empty($data['ticket_id']) ? Ticket::findOrFail($data['ticket_id']) : null,
            $data['notes'] ?? null), 'Vendor call logged.');
    }

    public function arrival(Request $request, VendorServiceLog $visit)
    {
        $data = $request->validate(['arrived_at' => 'required|date', 'technician' => 'nullable|string|max:255']);

        return $this->attempt(fn () => $this->vendors->recordArrival($visit, $this->actor($request),
            Carbon::parse($data['arrived_at']), $data['technician'] ?? null), 'Arrival recorded.');
    }

    public function outcome(Request $request, VendorServiceLog $visit)
    {
        $data = $request->validate([
            'outcome' => 'required|in:' . implode(',', VendorService::OUTCOMES),
            'closed_at' => 'required|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        return $this->attempt(fn () => $this->vendors->recordOutcome($visit, $this->actor($request), $data['outcome'],
            Carbon::parse($data['closed_at']), $data['notes'] ?? null), 'Visit outcome recorded.');
    }
}
