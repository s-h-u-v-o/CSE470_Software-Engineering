<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Builds the F11 availability report.
 *
 * All measures are derived from stored records:
 * - equipment downtime comes from the F10 downtime ledger;
 * - staffing unavailability comes from time-bounded authorizations and shifts;
 * - service unavailability is the union of both, never a double count.
 *
 * Only time inside the configured scheduled operating calendar is reported.
 */
class AvailabilityReport
{
    private const DAY_NAMES = [
        1 => 'Mon',
        2 => 'Tue',
        3 => 'Wed',
        4 => 'Thu',
        5 => 'Fri',
        6 => 'Sat',
        7 => 'Sun',
    ];

    public function __construct(private DowntimeLedger $downtime) {}

    /**
     * Build the report for a collection of assets.
     *
     * @param  Collection<int, Asset>  $assets
     * @return array{from: Carbon, to: Carbon, rows: Collection<int, array>, totals: array}
     */
    public function forAssets(Collection $assets, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $now = now();
        $to = ($to ?? $now->copy())->copy();
        $from = ($from ?? $to->copy()->subDays(30))->copy();

        if ($to->gt($now)) {
            $to = $now->copy();
        }

        if ($to->lte($from)) {
            throw ValidationException::withMessages([
                'window' => 'The report end must be after its start.',
            ]);
        }

        $rows = $assets
            ->map(fn (Asset $asset) => $this->forAsset($asset, $from, $to))
            ->values();

        return [
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => $this->totals($rows),
        ];
    }

    /**
     * Build one asset's row for the given window.
     */
    public function forAsset(Asset $asset, Carbon $from, Carbon $to): array
    {
        $from = $from->copy();
        $to = $to->copy();
        $now = now();

        if ($to->gt($now)) {
            $to = $now->copy();
        }

        if ($to->lte($from)) {
            throw ValidationException::withMessages([
                'window' => 'The report end must be after its start.',
            ]);
        }

        $asset->loadMissing(['category', 'statusEvents']);
        $schedule = $this->scheduleFor($asset);
        $windows = $this->scheduledWindows($asset, $from, $to, $schedule);

        if ($windows === []) {
            return $this->emptyRow($asset, $schedule, $this->emptyNote($asset, $from, $to));
        }

        $downtime = $this->downtime->forAsset($asset, $from, $to);
        $authorizations = $this->authorizationsFor($asset, $from, $to);
        $shifts = $this->shiftsFor($authorizations, $from, $to);

        $scheduledSeconds = 0;
        $plannedSeconds = 0;
        $unplannedSeconds = 0;
        $staffingSeconds = 0;
        $serviceSeconds = 0;

        foreach ($windows as $window) {
            $swept = $this->sweepWindow(
                $window,
                $downtime['intervals'],
                $authorizations,
                $shifts
            );

            $scheduledSeconds += $swept['scheduled'];
            $plannedSeconds += $swept['planned'];
            $unplannedSeconds += $swept['unplanned'];
            $staffingSeconds += $swept['staffing'];
            $serviceSeconds += $swept['service'];
        }

        return $this->row(
            $asset,
            $schedule,
            $scheduledSeconds,
            $plannedSeconds,
            $unplannedSeconds,
            $staffingSeconds,
            $serviceSeconds
        );
    }

    public static function formatBasisPoints(int $basisPoints): string
    {
        return intdiv($basisPoints, 100)
            .'.'
            .str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT)
            .'%';
    }

    /**
     * Resolve the operating calendar for an asset's category.
     */
    private function scheduleFor(Asset $asset): array
    {
        $config = config('availability', []);
        $default = $config['default'] ?? [
            'days' => [1, 2, 3, 4, 5, 6, 7],
            'start' => '08:00',
            'end' => '18:00',
        ];

        $category = $asset->category?->name;
        $override = $category !== null
            ? ($config['categories'][$category] ?? [])
            : [];

        $schedule = array_merge($default, $override);
        $schedule['days'] = array_values(array_map('intval', $schedule['days'] ?? []));

        return $schedule;
    }

    /**
     * Return the scheduled windows inside the asset's operational life.
     *
     * @return array<int, array{start: Carbon, end: Carbon}>
     */
    private function scheduledWindows(Asset $asset, Carbon $from, Carbon $to, array $schedule): array
    {
        $commissionedAt = $this->eventTime($asset, 'commissioned');

        if ($commissionedAt === null) {
            return [];
        }

        $start = $from->copy()->max($commissionedAt);
        $retiredAt = $this->eventTime($asset, 'retired');
        $end = $retiredAt !== null
            ? $to->copy()->min($retiredAt)
            : $to->copy();

        if ($end->lte($start) || $schedule['days'] === []) {
            return [];
        }

        $windows = [];
        $day = $start->copy()->startOfDay();
        $lastDay = $end->copy()->endOfDay();

        while ($day->lte($lastDay)) {
            if (in_array($day->isoWeekday(), $schedule['days'], true)) {
                $windowStart = $day->copy()->setTimeFromTimeString($schedule['start']);
                $windowEnd = $day->copy()->setTimeFromTimeString($schedule['end']);
                $clipStart = $windowStart->max($start);
                $clipEnd = $windowEnd->min($end);

                if ($clipEnd->gt($clipStart)) {
                    $windows[] = ['start' => $clipStart, 'end' => $clipEnd];
                }
            }

            $day->addDay();
        }

        return $windows;
    }

    /**
     * Sweep one scheduled window into exact sub-intervals.
     *
     * @param  array{start: Carbon, end: Carbon}  $window
     * @param  array<int, array{start: Carbon, end: Carbon, cause: string, minutes: int}>  $downtime
     * @param  Collection<int, OperatorAuthorization>  $authorizations
     * @param  Collection<int, RosterShift>  $shifts
     * @return array{scheduled: int, planned: int, unplanned: int, staffing: int, service: int}
     */
    private function sweepWindow(array $window, array $downtime, Collection $authorizations, Collection $shifts): array
    {
        $start = $window['start'];
        $end = $window['end'];
        $points = [
            $start->getTimestamp() => $start->copy(),
            $end->getTimestamp() => $end->copy(),
        ];

        foreach ($downtime as $interval) {
            if ($interval['start']->lt($end) && $interval['end']->gt($start)) {
                $clipStart = $interval['start']->copy()->max($start);
                $clipEnd = $interval['end']->copy()->min($end);
                $points[$clipStart->getTimestamp()] = $clipStart;
                $points[$clipEnd->getTimestamp()] = $clipEnd;
            }
        }

        foreach ($authorizations as $authorization) {
            foreach (['valid_from', 'valid_to'] as $field) {
                $point = $authorization->{$field}->copy();
                if ($point->gt($start) && $point->lt($end)) {
                    $points[$point->getTimestamp()] = $point;
                }
            }
        }

        foreach ($shifts as $shift) {
            foreach (['start_time', 'end_time'] as $field) {
                $point = $shift->{$field}->copy();
                if ($point->gt($start) && $point->lt($end)) {
                    $points[$point->getTimestamp()] = $point;
                }
            }
        }

        ksort($points);
        $points = array_values($points);

        $result = [
            'scheduled' => 0,
            'planned' => 0,
            'unplanned' => 0,
            'staffing' => 0,
            'service' => 0,
        ];

        for ($i = 0; $i < count($points) - 1; $i++) {
            $intervalStart = $points[$i];
            $intervalEnd = $points[$i + 1];
            $seconds = $intervalEnd->getTimestamp() - $intervalStart->getTimestamp();

            if ($seconds <= 0) {
                continue;
            }

            $midpoint = $intervalStart->copy()->addSeconds(intdiv($seconds, 2));
            $cause = $this->downtimeCauseAt($midpoint, $downtime);
            $staffed = $this->isStaffedAt($midpoint, $authorizations, $shifts);

            $result['scheduled'] += $seconds;

            if ($cause === 'planned') {
                $result['planned'] += $seconds;
            } elseif ($cause === 'unplanned') {
                $result['unplanned'] += $seconds;
            }

            if (! $staffed) {
                $result['staffing'] += $seconds;
            }

            if ($cause !== null || ! $staffed) {
                $result['service'] += $seconds;
            }
        }

        return $result;
    }

    private function downtimeCauseAt(Carbon $at, array $intervals): ?string
    {
        foreach ($intervals as $interval) {
            if ($interval['start']->lte($at) && $interval['end']->gt($at)) {
                return $interval['cause'];
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, OperatorAuthorization>  $authorizations
     * @param  Collection<int, RosterShift>  $shifts
     */
    private function isStaffedAt(Carbon $at, Collection $authorizations, Collection $shifts): bool
    {
        foreach ($authorizations as $authorization) {
            if ($authorization->valid_from->gt($at) || $authorization->valid_to->lt($at)) {
                continue;
            }

            $covered = $shifts->contains(
                fn (RosterShift $shift) => $shift->user_id === $authorization->user_id
                    && $shift->start_time->lte($at)
                    && $shift->end_time->gt($at)
            );

            if ($covered) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, OperatorAuthorization>
     */
    private function authorizationsFor(Asset $asset, Carbon $from, Carbon $to): Collection
    {
        if ($asset->asset_category_id === null) {
            return collect();
        }

        return OperatorAuthorization::query()
            ->where('asset_category_id', $asset->asset_category_id)
            ->where('valid_from', '<', $to)
            ->where('valid_to', '>=', $from)
            ->get();
    }

    /**
     * @param  Collection<int, OperatorAuthorization>  $authorizations
     * @return Collection<int, RosterShift>
     */
    private function shiftsFor(Collection $authorizations, Carbon $from, Carbon $to): Collection
    {
        $userIds = $authorizations->pluck('user_id')->unique()->values();

        if ($userIds->isEmpty()) {
            return collect();
        }

        return RosterShift::query()
            ->whereIn('user_id', $userIds)
            ->where('start_time', '<', $to)
            ->where('end_time', '>', $from)
            ->get();
    }

    private function eventTime(Asset $asset, string $state): ?Carbon
    {
        $event = $asset->statusEvents
            ->filter(fn ($event) => $event->next_state === $state)
            ->sortBy(fn ($event) => $event->occurred_at->getTimestamp())
            ->first();

        return $event?->occurred_at?->copy();
    }

    private function emptyNote(Asset $asset, Carbon $from, Carbon $to): string
    {
        $commissionedAt = $this->eventTime($asset, 'commissioned');

        if ($commissionedAt === null) {
            return 'Not yet commissioned.';
        }

        if ($commissionedAt->gte($to)) {
            return 'Not yet commissioned during the report window.';
        }

        $retiredAt = $this->eventTime($asset, 'retired');

        if ($retiredAt !== null && $retiredAt->lte($from)) {
            return 'Retired before the report window.';
        }

        return 'No scheduled operating time in the report window.';
    }

    private function emptyRow(Asset $asset, array $schedule, string $note): array
    {
        return [
            'asset' => $asset,
            'operational' => false,
            'note' => $note,
            'schedule' => $this->scheduleLabel($schedule),
            'scheduled_minutes' => 0,
            'planned_minutes' => 0,
            'unplanned_minutes' => 0,
            'unavailable_minutes' => 0,
            'staffing_unavailable_minutes' => 0,
            'service_unavailable_minutes' => 0,
            'equipment_availability_bp' => 0,
            'staffing_availability_bp' => 0,
            'service_availability_bp' => 0,
            'equipment_availability' => '0.00%',
            'staffing_availability' => '0.00%',
            'service_availability' => '0.00%',
        ];
    }

    private function row(
        Asset $asset,
        array $schedule,
        int $scheduledSeconds,
        int $plannedSeconds,
        int $unplannedSeconds,
        int $staffingSeconds,
        int $serviceSeconds
    ): array {
        $scheduled = intdiv($scheduledSeconds, 60);
        $planned = intdiv($plannedSeconds, 60);
        $unplanned = intdiv($unplannedSeconds, 60);
        $unavailable = $planned + $unplanned;
        $staffingUnavailable = intdiv($staffingSeconds, 60);
        $serviceUnavailable = intdiv($serviceSeconds, 60);

        $equipmentAvailable = max(0, $scheduled - $unavailable);
        $staffingAvailable = max(0, $scheduled - $staffingUnavailable);
        $serviceAvailable = max(0, $scheduled - $serviceUnavailable);

        $equipmentBp = $this->basisPoints($equipmentAvailable, $scheduled);
        $staffingBp = $this->basisPoints($staffingAvailable, $scheduled);
        $serviceBp = $this->basisPoints($serviceAvailable, $scheduled);

        return [
            'asset' => $asset,
            'operational' => true,
            'note' => null,
            'schedule' => $this->scheduleLabel($schedule),
            'scheduled_minutes' => $scheduled,
            'planned_minutes' => $planned,
            'unplanned_minutes' => $unplanned,
            'unavailable_minutes' => $unavailable,
            'staffing_unavailable_minutes' => $staffingUnavailable,
            'service_unavailable_minutes' => $serviceUnavailable,
            'equipment_availability_bp' => $equipmentBp,
            'staffing_availability_bp' => $staffingBp,
            'service_availability_bp' => $serviceBp,
            'equipment_availability' => self::formatBasisPoints($equipmentBp),
            'staffing_availability' => self::formatBasisPoints($staffingBp),
            'service_availability' => self::formatBasisPoints($serviceBp),
        ];
    }

    private function totals(Collection $rows): array
    {
        $scheduled = (int) $rows->sum('scheduled_minutes');
        $planned = (int) $rows->sum('planned_minutes');
        $unplanned = (int) $rows->sum('unplanned_minutes');
        $unavailable = (int) $rows->sum('unavailable_minutes');
        $staffingUnavailable = (int) $rows->sum('staffing_unavailable_minutes');
        $serviceUnavailable = (int) $rows->sum('service_unavailable_minutes');

        if ($scheduled <= 0) {
            return [
                'assets' => $rows->count(),
                'operational_assets' => $rows->where('operational', true)->count(),
                'scheduled_minutes' => 0,
                'planned_minutes' => $planned,
                'unplanned_minutes' => $unplanned,
                'unavailable_minutes' => $unavailable,
                'staffing_unavailable_minutes' => $staffingUnavailable,
                'service_unavailable_minutes' => $serviceUnavailable,
                'equipment_availability_bp' => null,
                'staffing_availability_bp' => null,
                'service_availability_bp' => null,
                'equipment_availability' => 'N/A',
                'staffing_availability' => 'N/A',
                'service_availability' => 'N/A',
            ];
        }

        $equipmentBp = $this->basisPoints(max(0, $scheduled - $unavailable), $scheduled);
        $staffingBp = $this->basisPoints(max(0, $scheduled - $staffingUnavailable), $scheduled);
        $serviceBp = $this->basisPoints(max(0, $scheduled - $serviceUnavailable), $scheduled);

        return [
            'assets' => $rows->count(),
            'operational_assets' => $rows->where('operational', true)->count(),
            'scheduled_minutes' => $scheduled,
            'planned_minutes' => $planned,
            'unplanned_minutes' => $unplanned,
            'unavailable_minutes' => $unavailable,
            'staffing_unavailable_minutes' => $staffingUnavailable,
            'service_unavailable_minutes' => $serviceUnavailable,
            'equipment_availability_bp' => $equipmentBp,
            'staffing_availability_bp' => $staffingBp,
            'service_availability_bp' => $serviceBp,
            'equipment_availability' => self::formatBasisPoints($equipmentBp),
            'staffing_availability' => self::formatBasisPoints($staffingBp),
            'service_availability' => self::formatBasisPoints($serviceBp),
        ];
    }

    private function basisPoints(int $availableMinutes, int $scheduledMinutes): int
    {
        if ($scheduledMinutes <= 0) {
            return 0;
        }

        return (int) intdiv($availableMinutes * 10000, $scheduledMinutes);
    }

    private function scheduleLabel(array $schedule): string
    {
        $days = $schedule['days'];
        $dayLabel = count($days) === 7
            ? 'Daily'
            : implode(', ', array_map(fn (int $day) => self::DAY_NAMES[$day] ?? '', $days));

        return $dayLabel.' '.$schedule['start'].'-'.$schedule['end'];
    }
}
