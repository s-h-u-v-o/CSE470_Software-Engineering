<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Services\StaffingService;
use Illuminate\View\View;

class ReadinessController extends Controller
{
    /**
     * Show technical readiness, staffing readiness and service availability
     * for every asset at the current server time.
     */
    public function index(StaffingService $staffingService): View
    {
        $assets = Asset::query()
            ->with(['category', 'commissioningChecklists', 'tickets', 'holds'])
            ->orderBy('name')
            ->get();

        $rows = $assets->map(fn (Asset $asset) => [
            'asset' => $asset,
            'availability' => $staffingService->availabilityFor($asset),
        ]);

        $summary = [
            'total' => $rows->count(),
            'technically_ready' => $rows
                ->filter(fn (array $row) => $row['availability']['technical']['technically_ready'])
                ->count(),
            'staffed' => $rows
                ->filter(fn (array $row) => $row['availability']['staffing']['staffed'])
                ->count(),
            'service_available' => $rows
                ->filter(fn (array $row) => $row['availability']['service_available'])
                ->count(),
        ];

        return view('readiness.dashboard', compact('rows', 'summary'));
    }
}
