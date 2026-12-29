<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\CalibrationRecord;
use App\Models\User;
use App\Services\CalibrationService;
use App\Support\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CalibrationController extends Controller
{
    public function store(Request $request, Asset $asset, CalibrationService $service): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require($actor, 'record calibration or safety checks', Role::ENGINEER, Role::SUPERVISOR);

        $data = $request->validate([
            'check_type' => ['required', 'in:calibration,safety'],
            'checked_at' => ['required', 'date', 'before_or_equal:now'],
            'valid_until' => ['required', 'date', 'after_or_equal:checked_at'],
            'result' => ['required', 'in:pass,fail'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'readings' => ['required', 'array', 'min:1', 'max:50'],
            'readings.*.name' => ['required', 'string', 'max:100'],
            'readings.*.value' => ['required', 'numeric'],
            'readings.*.unit' => ['nullable', 'string', 'max:50'],
            'certificate' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $service->record($asset, $actor, $data, $data['certificate']);

        return redirect()->route('assets.show', $asset)->with('success', 'Calibration or safety record saved.');
    }

    public function download(Request $request, Asset $asset, CalibrationRecord $calibrationRecord): BinaryFileResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require(
            $actor,
            'view calibration certificates',
            Role::ENGINEER,
            Role::SUPERVISOR,
            Role::ADMINISTRATOR,
            Role::AUDITOR
        );
        abort_unless($calibrationRecord->asset_id === $asset->id, 404);

        $verification = $calibrationRecord->certificateVerification();
        abort_unless(
            $verification['status'] === 'verified',
            409,
            'The calibration certificate is missing, altered, or has invalid integrity metadata.'
        );

        return response()->download(
            Storage::disk('local')->path($calibrationRecord->certificate_path),
            "calibration-record-{$calibrationRecord->id}.".pathinfo($calibrationRecord->certificate_path, PATHINFO_EXTENSION)
        );
    }
}
