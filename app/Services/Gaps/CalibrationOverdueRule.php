<?php

namespace App\Services\Gaps;

use App\Models\Asset;
use App\Models\CalibrationRecord;
use Illuminate\Support\Carbon;

/**
 * G6: a required check is missing, failed, has no validity date, or is expired.
 */
class CalibrationOverdueRule implements GapRule
{
    public function code(): string
    {
        return 'G6';
    }

    public function title(): string
    {
        return 'Required calibration or safety check overdue';
    }

    public function evaluate(Carbon $now): array
    {
        $assets = Asset::query()
            ->whereHas('category', fn ($query) => $query->where('requires_calibration', true))
            ->with(['category', 'calibrationRecords' => fn ($query) => $query
                ->orderByDesc('checked_at')
                ->orderByDesc('id')])
            ->orderBy('id')
            ->get();

        $findings = [];
        foreach ($assets as $asset) {
            $latestByType = $asset->calibrationRecords->groupBy('check_type')
                ->map(fn ($records) => $records->first());

            if ($latestByType->isEmpty()) {
                $findings[] = new GapFindingData(
                    'G6',
                    'asset',
                    $asset->id,
                    "Asset #{$asset->id} ({$asset->name}) belongs to category {$asset->category->name}, which requires calibration, but has no calibration or safety check record.",
                    [
                        'asset_id' => $asset->id,
                        'category_id' => $asset->asset_category_id,
                        'calibration_record_ids' => [],
                    ],
                    'Record the required calibration or safety check and its validity period.',
                    'missing_record',
                );
                continue;
            }

            foreach ($latestByType as $checkType => $record) {
                $missingValidity = $record->valid_until === null;
                if (!$record->isFailed() && !$missingValidity && !$record->isExpiredAt($now)) {
                    continue;
                }

                $reason = $record->isFailed()
                    ? "most recent {$checkType} record #{$record->id} failed"
                    : ($missingValidity
                        ? "most recent {$checkType} record #{$record->id} has no validity end date"
                        : "{$checkType} record #{$record->id} expired on {$record->valid_until->toDateTimeString()}");

                $findings[] = new GapFindingData(
                    'G6',
                    'asset',
                    $asset->id,
                    "Asset #{$asset->id} ({$asset->name}) requires calibration, but its {$reason}.",
                    [
                        'asset_id' => $asset->id,
                        'category_id' => $asset->asset_category_id,
                        'calibration_record_id' => $record->id,
                        'check_type' => $record->check_type,
                        'result' => $record->result,
                        'valid_until' => $record->valid_until?->toIso8601String(),
                    ],
                    'Complete and record a passing, in-date calibration or safety check.',
                    "{$checkType}:{$record->id}",
                );
            }
        }

        return $findings;
    }
}
