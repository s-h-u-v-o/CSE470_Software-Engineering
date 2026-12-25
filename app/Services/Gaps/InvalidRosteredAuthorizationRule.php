<?php

namespace App\Services\Gaps;

use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use Illuminate\Support\Carbon;

/**
 * G10: an operator is on shift for an asset category but has no valid authorization for it.
 */
class InvalidRosteredAuthorizationRule implements GapRule
{
    public function code(): string
    {
        return 'G10';
    }

    public function title(): string
    {
        return 'Rostered operator authorization invalid';
    }

    public function evaluate(Carbon $now): array
    {
        $shifts = RosterShift::query()
            ->where('start_time', '<=', $now)
            ->where('end_time', '>', $now)
            ->with('user.authorizations.assetCategory.assets')
            ->orderBy('id')
            ->get();

        $findings = [];
        foreach ($shifts as $shift) {
            $user = $shift->user;
            if (!$user) {
                continue;
            }

            foreach ($user->authorizations as $authorization) {
                $category = $authorization->assetCategory;
                if (!$category || $category->assets->isEmpty()) {
                    continue;
                }

                $validAuthorizationExists = $user->authorizations
                    ->where('asset_category_id', $authorization->asset_category_id)
                    ->contains(fn (OperatorAuthorization $candidate) => $candidate->valid_from->lte($now)
                        && $candidate->valid_to->gte($now));
                $isInvalid = $authorization->valid_from->gt($now) || $authorization->valid_to->lt($now);

                if (!$isInvalid || $validAuthorizationExists) {
                    continue;
                }

                $condition = $authorization->valid_from->gt($now)
                    ? "is not valid until {$authorization->valid_from->toDateTimeString()}"
                    : "expired on {$authorization->valid_to->toDateTimeString()}";
                $assetIds = $category->assets->pluck('id')->all();
                $findings[] = new GapFindingData(
                    'G10',
                    'operator_authorization',
                    $authorization->id,
                    "Operator {$user->name} is rostered on shift #{$shift->id}, but authorization #{$authorization->id} for {$category->name} {$condition}.",
                    [
                        'authorization_id' => $authorization->id,
                        'operator_id' => $user->id,
                        'roster_shift_id' => $shift->id,
                        'asset_category_id' => $category->id,
                        'asset_ids' => $assetIds,
                        'valid_from' => $authorization->valid_from->toIso8601String(),
                        'valid_to' => $authorization->valid_to->toIso8601String(),
                    ],
                    'Renew or correct the category authorization, or adjust the operator roster.',
                    "shift:{$shift->id}:authorization:{$authorization->id}",
                );
            }
        }

        return $findings;
    }
}
