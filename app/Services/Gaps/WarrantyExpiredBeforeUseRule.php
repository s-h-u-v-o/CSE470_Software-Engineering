<?php

namespace App\Services\Gaps;

use App\Models\WarrantyTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * G2: warranty or AMC has ended before an asset is commissioned or while it is out of service.
 */
class WarrantyExpiredBeforeUseRule implements GapRule
{
    public function code(): string
    {
        return 'G2';
    }

    public function title(): string
    {
        return 'Warranty expired before use or during service outage';
    }

    public function evaluate(Carbon $now): array
    {
        $terms = WarrantyTerm::query()
            ->where('end_date', '<', $now->toDateString())
            ->whereHas('asset', function (Builder $query) use ($now) {
                $query->where(function (Builder $stateQuery) use ($now) {
                    $stateQuery->whereNotIn('lifecycle_state', ['commissioned', 'retired'])
                        ->orWhereHas('holds', function (Builder $holdQuery) use ($now) {
                            $holdQuery->where('type', 'out_of_service')
                                ->where('started_at', '<=', $now)
                                ->where(function (Builder $activeQuery) use ($now) {
                                    $activeQuery->whereNull('ended_at')
                                        ->orWhere('ended_at', '>', $now);
                                });
                        });
                });
            })
            ->with(['asset.holds'])
            ->orderBy('end_date')
            ->orderBy('id')
            ->get();

        $findings = [];
        foreach ($terms as $term) {
            $asset = $term->asset;
            if (!$asset) {
                continue;
            }

            $outOfService = $asset->holds->contains(
                fn ($hold) => $hold->type === 'out_of_service'
                    && $hold->started_at->lte($now)
                    && (!$hold->ended_at || $hold->ended_at->gt($now))
            );
            $reason = $asset->lifecycle_state !== 'commissioned' && $asset->lifecycle_state !== 'retired'
                ? "lifecycle is {$asset->lifecycle_state}"
                : 'an active out-of-service hold is recorded';

            $findings[] = new GapFindingData(
                'G2',
                'warranty_term',
                $term->id,
                "Warranty/AMC term #{$term->id} for asset #{$asset->id} expired on {$term->end_date} while {$reason}.",
                [
                    'warranty_term_id' => $term->id,
                    'asset_id' => $asset->id,
                    'term_type' => $term->term_type,
                    'provider_name' => $term->provider_name,
                    'end_date' => (string) $term->end_date,
                    'lifecycle_state' => $asset->lifecycle_state,
                    'out_of_service' => $outOfService,
                ],
                'Review the coverage gap and record renewal or the reason the asset remains unavailable.',
            );
        }

        return $findings;
    }
}
