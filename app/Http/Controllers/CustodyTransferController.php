<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDomainActions;
use App\Models\Asset;
use App\Models\CustodyTransfer;
use App\Models\User;
use App\Services\CustodyTransferService;
use Illuminate\Http\Request;

class CustodyTransferController extends Controller
{
    use HandlesDomainActions;

    public function index()
    {
        return view('custody-transfers.index', [
            'transfers' => CustodyTransfer::with(['asset', 'sender', 'receiver', 'initiator'])
                ->latest()
                ->get(),
            'assets' => Asset::with(['category', 'custodian'])
                ->where('lifecycle_state', '!=', 'retired')
                ->orderBy('name')
                ->get(),
            'users' => User::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, CustodyTransferService $service)
    {
        $data = $request->validate([
            'asset_id' => 'required|integer|exists:assets,id',
            'from_user_id' => 'required|integer|exists:users,id',
            'to_user_id' => 'required|integer|exists:users,id',
            'notes' => 'nullable|string|max:2000',
        ]);

        return $this->attempt(function () use ($request, $service, $data) {
            $service->initiate(
                Asset::findOrFail($data['asset_id']),
                User::findOrFail($data['from_user_id']),
                User::findOrFail($data['to_user_id']),
                $this->actor($request),
                $data['notes'] ?? null,
            );

            return back()->with('success', 'Custody transfer initiated.');
        });
    }

    public function confirmSender(Request $request, CustodyTransfer $custodyTransfer, CustodyTransferService $service)
    {
        return $this->attempt(function () use ($request, $custodyTransfer, $service) {
            $service->confirmSender($custodyTransfer, $this->actor($request));

            return back()->with('success', 'Sender confirmation recorded.');
        });
    }

    public function confirmReceiver(Request $request, CustodyTransfer $custodyTransfer, CustodyTransferService $service)
    {
        return $this->attempt(function () use ($request, $custodyTransfer, $service) {
            $service->confirmReceiver($custodyTransfer, $this->actor($request));

            return back()->with('success', 'Receiver confirmation recorded.');
        });
    }
}