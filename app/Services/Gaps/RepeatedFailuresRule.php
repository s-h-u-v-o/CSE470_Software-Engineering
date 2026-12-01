<?php

namespace App\Services\Gaps;

use App\Models\CorrectiveAction;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use LogicException;

/** G9: repeated failures on one asset without a corrective action covering the current cohort. */
class RepeatedFailuresRule implements GapRule
{
    public function code(): string
    {
        return 'G9';
    }

    public function title(): string
    {
        return 'Repeated failures without corrective action';
    }

    public function evaluate(Carbon $now): array
    {
        $this->assertConfiguration();
        $cutoff = $now->copy()->subDays($this->windowDays());
        $ticketsByAsset = Ticket::query()
            ->select(['id', 'asset_id', 'occurred_at'])
            ->where('occurred_at', '>=', $cutoff)
            ->where('occurred_at', '<=', $now)
            ->orderBy('asset_id')
            ->orderBy('id')
            ->get()
            ->groupBy('asset_id');

        $assetIds = $ticketsByAsset
            ->filter(fn ($tickets) => $tickets->count() >= $this->threshold())
            ->keys();
        if ($assetIds->isEmpty()) {
            return [];
        }

        $actionsByAsset = CorrectiveAction::query()
            ->whereIn('asset_id', $assetIds)
            ->with('tickets:id')
            ->get()
            ->groupBy('asset_id');

        $findings = [];
        foreach ($assetIds as $assetId) {
            $ticketIds = $ticketsByAsset[$assetId]->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($this->actionsCovering($actionsByAsset->get($assetId, collect()), $ticketIds)) {
                continue;
            }

            $list = implode(', #', $ticketIds);
            $count = count($ticketIds);
            $window = $this->windowDays();
            $findings[] = new GapFindingData(
                'G9',
                'asset',
                (int) $assetId,
                "Asset #{$assetId} has {$count} failure tickets (#{$list}) within {$window} days and no corrective action covering them.",
                [
                    'asset_id' => (int) $assetId,
                    'ticket_ids' => $ticketIds,
                    'ticket_count' => $count,
                    'window_days' => $window,
                    'window_start' => $cutoff->toIso8601String(),
                ],
                'Review the ticket history and create a corrective action with an assigned owner.',
                'ticket_ids:' . implode(',', $ticketIds),
            );
        }

        return $findings;
    }

    public function currentTicketIds(int $assetId, Carbon $now, bool $lockForUpdate = false): array
    {
        $this->assertConfiguration();

        $query = Ticket::query()
            ->where('asset_id', $assetId)
            ->where('occurred_at', '>=', $now->copy()->subDays($this->windowDays()))
            ->where('occurred_at', '<=', $now)
            ->orderBy('id');
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function hasActionCovering(int $assetId, array $ticketIds): bool
    {
        if ($ticketIds === []) {
            return false;
        }

        $actions = CorrectiveAction::query()
            ->where('asset_id', $assetId)
            ->with('tickets:id')
            ->get();

        return $this->actionsCovering($actions, $ticketIds);
    }

    public function threshold(): int
    {
        return (int) config('gaps.repeated_failure_threshold', 3);
    }

    public function windowDays(): int
    {
        return (int) config('gaps.repeated_failure_window_days', 90);
    }

    private function actionsCovering(iterable $actions, array $ticketIds): bool
    {
        foreach ($actions as $action) {
            $actionTicketIds = $action->tickets->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (array_diff($ticketIds, $actionTicketIds) === []) {
                return true;
            }
        }

        return false;
    }

    private function assertConfiguration(): void
    {
        if ($this->threshold() < 1 || $this->windowDays() < 1) {
            throw new LogicException('G9 threshold and window days must both be positive integers.');
        }
    }
}
