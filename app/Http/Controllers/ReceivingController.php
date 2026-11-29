<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\ReceivingService;

class ReceivingController extends Controller
{
    /**
     * Show the form for receiving a new asset.
     */
    public function create()
    {
        return view('receiving.create');
    }

    /**
     * Store a newly created asset in storage.
     */
    public function store(Request $request, ReceivingService $service)
    {
        // 1. Validate the request
        $data = $request->validate([
            'asset_category_id' => 'required|exists:asset_categories,id',
            'name' => 'required|string|max:255',
            'serial_number' => 'required|string|max:255',
            'received_date' => 'required|date',
            'provider_name' => 'required|string|max:255',
            'term_type' => 'required|in:warranty,amc',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
        ]);

        try {
            // 2. Call the service to handle business logic (duplicate check, transaction)
            // Note: We use auth()->id() ?? 1 because you might not have authentication fully set up yet.
            $asset = $service->receiveAsset($data, auth()->id() ?? 1);
            
            // 3. Redirect with success message
            return redirect()->route('assets.index')->with('success', 'Asset received successfully!');
            
        } catch (\Exception $e) {
            // 4. Handle expected errors (like duplicate serial number)
            return back()->withErrors(['serial_number' => $e->getMessage()])->withInput();
        }
    }
}