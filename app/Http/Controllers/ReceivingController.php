<?php

namespace App\Http\Controllers;

use App\Models\User;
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
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'Authentication required.');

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
            $service->receiveAsset($data, (int) $actor->getKey());
            
            // 3. Redirect with success message
            return redirect()->route('assets.index')->with('success', 'Asset received successfully!');
            
        } catch (\Exception $e) {
            // 4. Handle expected errors (like duplicate serial number)
            return back()->withErrors(['serial_number' => $e->getMessage()])->withInput();
        }
    }
}