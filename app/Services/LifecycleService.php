<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\StatusEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Exception;

class LifecycleService
{
    public function __construct(private AuditChainService $audit)
    {
    }

    // Section 6A: The only valid transitions
    protected array $allowedTransitions = [
        'received_crated' => ['installed'],
        'installed' => ['commissioned'],
        'commissioned' => ['retired'],
        'retired' => [], 
    ];

    public function transition(Asset $asset, string $newState, int $actorId): Asset
    {
        return DB::transaction(function () use ($asset, $newState, $actorId) {
            $locked = Asset::query()->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            $currentState = $locked->lifecycle_state;

            if (!in_array($newState, $this->allowedTransitions[$currentState] ?? [], true)) {
                throw new Exception("Invalid lifecycle transition from '{$currentState}' to '{$newState}'.");
            }

            if ($newState === 'commissioned') {
                $mandatoryItems = $locked->commissioningChecklists()->where('is_mandatory', true)->get();
                if ($mandatoryItems->isEmpty()) {
                    throw new Exception("Cannot commission asset: No mandatory checklist items found.");
                }

                $failedItems = $mandatoryItems->where('is_passed', false);
                if ($failedItems->isNotEmpty()) {
                    $failedNames = $failedItems->pluck('item_name')->join(', ');
                    throw new Exception("Cannot commission asset. Failed/pending items: {$failedNames}");
                }
            }

            $locked->lifecycle_state = $newState;
            $locked->save();

            StatusEvent::create([
                'asset_id' => $locked->id,
                'previous_state' => $currentState,
                'next_state' => $newState,
                'occurred_at' => now(),
                'recorded_at' => now(),
                'actor_id' => $actorId,
                'reason' => 'Lifecycle transition',
            ]);

            $this->audit->append('asset.lifecycle_transition', [
                'asset_id' => $locked->id,
                'from_state' => $currentState,
                'to_state' => $newState,
            ], User::findOrFail($actorId), $locked);

            $asset->setRawAttributes($locked->getAttributes(), true);

            return $asset;
        });
    }
}