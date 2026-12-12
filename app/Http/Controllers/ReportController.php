<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Services\AvailabilityReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    /**
     * F11: planned, unplanned and service unavailability inside scheduled time.
     */
    public function availability(Request $request, AvailabilityReport $availabilityReport): View|RedirectResponse
    {
        $validator = Validator::make($request->query(), [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('reports.availability')
                ->with('error', $validator->errors()->first());
        }

        $from = $request->filled('from') ? Carbon::parse($request->query('from')) : null;
        $to = $request->filled('to') ? Carbon::parse($request->query('to')) : null;

        if ($from !== null && $to !== null && $to->lte($from)) {
            return redirect()
                ->route('reports.availability')
                ->with('error', 'The report end must be after its start.');
        }

        $assets = Asset::query()
            ->with(['category', 'statusEvents'])
            ->orderBy('name')
            ->get();

        try {
            $report = $availabilityReport->forAssets($assets, $from, $to);
        } catch (ValidationException $exception) {
            return redirect()
                ->route('reports.availability')
                ->with('error', collect($exception->errors())->flatten()->first());
        }

        return view('reports.availability', $report);
    }
}
