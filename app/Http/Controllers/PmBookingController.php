<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDomainActions;
use App\Models\PmBooking;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmBookingService;
use App\Support\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** F15: PM slot booking screen. Validates input and calls PmBookingService. */
class PmBookingController extends Controller
{
    use HandlesDomainActions;

    public function __construct(private PmBookingService $bookings)
    {
    }

    public function index()
    {
        return view('pm.bookings', [
            'open' => PmBooking::with(['plan.asset', 'plan.category', 'engineer'])->open()->orderBy('starts_at')->get(),
            'history' => PmBooking::with(['plan.asset', 'plan.category', 'engineer'])
                ->where(fn ($q) => $q->where('status', '!=', 'booked')->orWhere('starts_at', '<', now())->orWhere(fn ($done) => $done->done()))
                ->latest('updated_at')->limit(25)->get(),
            'plans' => PmPlan::with(['asset', 'category'])->active()
                ->whereDoesntHave('asset', fn ($asset) => $asset->where('lifecycle_state', 'retired'))
                ->orderBy('next_due_at')->get(),
            'engineers' => User::where('role', Role::ENGINEER)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'pm_plan_id' => 'required|integer|exists:pm_plans,id',
            'engineer_id' => 'required|integer|exists:users,id',
            'starts_at' => 'required|date',
        ]);

        return $this->attempt(function () use ($request, $data) {
            $booking = $this->bookings->book(PmPlan::findOrFail($data['pm_plan_id']), User::findOrFail($data['engineer_id']),
                $this->actor($request), Carbon::parse($data['starts_at']));

            return back()->with('success', "Booking #{$booking->id} saved.");
        });
    }

    public function reschedule(Request $request, PmBooking $booking)
    {
        $data = $request->validate([
            'starts_at' => 'required|date',
            'engineer_id' => 'nullable|integer|exists:users,id',
            'reason' => 'required|string|max:2000',
        ]);

        return $this->attempt(function () use ($request, $booking, $data) {
            $new = $this->bookings->reschedule($booking, $this->actor($request), Carbon::parse($data['starts_at']),
                !empty($data['engineer_id']) ? User::findOrFail($data['engineer_id']) : null, $data['reason']);

            return back()->with('success', "Booking #{$booking->id} moved; new booking #{$new->id}.");
        });
    }

    public function cancel(Request $request, PmBooking $booking)
    {
        $data = $request->validate(['reason' => 'required|string|max:2000']);

        return $this->attempt(fn () => $this->bookings->cancel($booking, $this->actor($request), $data['reason']), "Booking #{$booking->id} cancelled.");
    }
}
