<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CalibrationRecord;
use Illuminate\Support\Carbon;

class ReadinessService
{
    private const OPEN_TICKET_STATES = [
        'reported', 'triaged', 'assigned', 'awaiting_parts', 'awaiting_vendor', 'repaired',
    ];

    /** Return a derived result; readiness is never persisted on the asset. */
    public function for(Asset $asset, ?Carbon $at = null): array
    {
        $at ??= now();
        $asset->loadMissing(['category', 'commissioningChecklists', 'tickets', 'holds', 'calibrationRecords']);

        $activeHolds = $asset->holds
            ->filter(fn ($hold) => $hold->started_at->lte($at) && (!$hold->ended_at || $hold->ended_at->gt($at)));
        $quarantine = $activeHolds->firstWhere('type', 'quarantine');
        $outOfService = $activeHolds->firstWhere('type', 'out_of_service');
        $blockingTicket = $asset->tickets
            ->filter(fn ($ticket) => in_array($ticket->state, self::OPEN_TICKET_STATES, true))
            ->first(fn ($ticket) => $ticket->severity === 'critical'
                || ($ticket->severity === 'major' && config('readiness.major_blocks', false)));
        $failedChecks = $asset->commissioningChecklists
            ->filter(fn ($item) => $item->is_mandatory && !$item->is_passed);
        $calibrationBlocker = $this->calibrationBlockerFor($asset, $at);

        // The precedence is part of the displayed result, while blockers are reported independently.
        if ($quarantine) {
            $state = 'quarantined';
            $blocker = $quarantine->reason;
        } elseif ($blockingTicket) {
            $state = 'blocked_by_ticket';
            $blocker = $blockingTicket->description;
        } elseif ($outOfService) {
            $state = 'out_of_service';
            $blocker = $outOfService->reason;
        } elseif ($asset->lifecycle_state !== 'commissioned' || $failedChecks->isNotEmpty()) {
            $state = 'not_ready';
            $blocker = $asset->lifecycle_state !== 'commissioned'
                ? 'Lifecycle is ' . str_replace('_', ' ', $asset->lifecycle_state)
                : 'Required checks pending: ' . $failedChecks->pluck('item_name')->join(', ');
        } elseif ($calibrationBlocker !== null) {
            $state = 'not_ready';
            $blocker = $calibrationBlocker;
        } else {
            $state = 'technically_ready';
            $blocker = null;
        }

        return [
            'state' => $state,
            'technically_ready' => $state === 'technically_ready',
            'blocker' => $blocker,
            'active_holds' => $activeHolds->values(),
            'blocking_ticket' => $blockingTicket,
            'failed_checks' => $failedChecks->values(),
            'calibration_blocker' => $calibrationBlocker,
        ];
    }

    /**
     * Evaluate F24 calibration/safety records as of $at.
     *
     * - Categories with requires_calibration = true require at least one valid,
     *   passing, non-expired record for every recorded check type.
     * - Any asset with a latest check record that failed is blocked regardless
     *   of category flag.
     */
    private function calibrationBlockerFor(Asset $asset, Carbon $at): ?string
    {
        $requiresCalibration = (bool) $asset->category?->requires_calibration;

        $latestByType = $asset->calibrationRecords
            ->filter(fn (CalibrationRecord $record) => $record->checked_at !== null && $record->checked_at->lte($at))
            ->sort(fn (CalibrationRecord $a, CalibrationRecord $b) => [$b->checked_at->getTimestamp(), $b->id] <=> [$a->checked_at->getTimestamp(), $a->id])
            ->groupBy('check_type')
            ->map(fn ($records) => $records->first());

        if ($requiresCalibration && $latestByType->isEmpty()) {
            return 'Required calibration or safety check record missing';
        }

        foreach ($latestByType as $checkType => $record) {
            /** @var CalibrationRecord $record */
            if ($record->isFailed()) {
                return ucfirst((string) $checkType) . " check failed on {$record->checked_at->format('Y-m-d')}";
            }

            if ($requiresCalibration) {
                if ($record->valid_until === null) {
                    return ucfirst((string) $checkType) . ' check has no validity end date';
                }
                if ($record->isExpiredAt($at)) {
                    return ucfirst((string) $checkType) . " check expired on {$record->valid_until->format('Y-m-d')}";
                }
            }
        }

        return null;
    }
}
