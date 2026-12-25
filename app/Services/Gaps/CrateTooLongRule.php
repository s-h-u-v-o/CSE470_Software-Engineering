<?php

namespace App\Services\Gaps;

use App\Models\Asset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * G1: asset remains received_crated longer than a configured threshold.
 */
class CrateTooLongRule implements GapRule
{
    public function code(): string
    {
        return 'G1';
    }

    public function title(): string
    {
        return 'Asset crated too long';
    }

    public function evaluate(Carbon $now): array
    {
        $days = (int) config('gaps.crated_days', 30);
        $cutoff = $now->copy()->subDays($days);
        $findings = [];

        $assets = Asset::query()
            ->where('lifecycle_state', 'received_crated')
            ->whereHas('receiving', fn (Builder $query) => $query->where('received_date', '<=', $cutoff))
            ->with('receiving')
            ->get();

        foreach ($assets as $asset) {
            $receivedAt = $asset->receiving?->received_date;
            if (!$receivedAt) {
                continue;
            }

            $age = (int) floor($receivedAt->diffInDays($now, true));
            $findings[] = new GapFindingData(
                'G1', 'asset', $asset->id,
                "Asset #{$asset->id} ({$asset->name}) has been received_crated for {$age} days (threshold {$days}).",
                ['asset_id' => $asset->id, 'lifecycle_state' => $asset->lifecycle_state, 'since' => $receivedAt->toIso8601String()],
                'Install and commission the asset, or record why it remains in storage.',
            );
        }

        return $findings;
    }
}
