<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Receiving;
use App\Models\WarrantyTerm;
use App\Models\StatusEvent;
use App\Models\User;
use App\Services\AuditChainService;
use Illuminate\Support\Facades\DB;
use Exception;

class ReceivingService
{
    public function __construct(private AuditChainService $audit)
    {
    }

    /**
     * Record the arrival of a new asset.
     */
    public function receiveAsset(array $data, int $receivedBy): Asset
    {
        // 1. Enforce F02 Acceptance Criterion: Duplicate serial rejected
        if (Asset::where('serial_number', $data['serial_number'])->exists()) {
            throw new Exception("Duplicate serial number: {$data['serial_number']} already exists in the system.");
        }

        // 2. Use a transaction to ensure all records are saved together
        return DB::transaction(function () use ($data, $receivedBy) {
            $actor = User::findOrFail($receivedBy);
            
            // Create the Asset
            $asset = Asset::create([
                'asset_category_id' => $data['asset_category_id'],
                'name' => $data['name'],
                'serial_number' => $data['serial_number'],
                'lifecycle_state' => 'received_crated', // Default starting state
            ]);

            // Record the Receiving
            $receiving = Receiving::create([
                'asset_id' => $asset->id,
                'received_by' => $receivedBy,
                'received_date' => $data['received_date'] ?? now(),
            ]);

            // Record the Warranty / AMC Term
            $warranty = WarrantyTerm::create([
                'asset_id' => $asset->id,
                'provider_name' => $data['provider_name'],
                'term_type' => $data['term_type'], // 'warranty' or 'amc'
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
            ]);

            // Log the initial status event (required for your append-only ledger)
            StatusEvent::create([
                'asset_id' => $asset->id,
                'previous_state' => null,
                'next_state' => 'received_crated',
                'occurred_at' => now(),
                'recorded_at' => now(),
                'actor_id' => $receivedBy,
                'reason' => 'Asset received into inventory',
            ]);

            $this->audit->append('asset.received', [
                'asset_id' => $asset->id,
                'receiving_id' => $receiving->id,
                'warranty_term_id' => $warranty->id,
                'serial_number' => $asset->serial_number,
            ], $actor, $asset);

            return $asset;
        });
    }
}