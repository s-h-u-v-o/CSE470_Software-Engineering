<?php

namespace App\Services;

use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\PmPlan;
use App\Models\User;
use App\Support\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * F14: PM scheduler with weighted-tardiness comparison.
 *
 * Objective: minimize total weighted tardiness
 *   T = sum_i w_i * max(0, C_i - D_i)
 * where w_i is criticality weight, C_i is scheduled completion and D_i is the
 * effective due time (approved deferral revised date when active).
 *
 * Constraints enforced by greedy/brute-force schedules:
 * - assignee is a biomedical engineer;
 * - engineer holds a valid authorization for the plan's asset category;
 * - engineer has a roster shift covering the whole task duration;
 * - task stays inside a scheduled operating window;
 * - no engineer is double-booked.
 *
 * The naive baseline is intentionally constraint-blind: it assigns tasks in
 * earliest-due order to one engineer sequentially. It is reported for
 * comparison only, not as a valid operational schedule.
 */
class PmScheduler
{
    public function __construct(private PmDeferralService $deferrals) {}

    /**
     * Build a schedule proposal for active plans that have a due date.
     *
     * @return array<string, mixed>
     */
    public function build(array $planIds = [], ?Carbon $horizonEnd = null): array
    {
        $now = now()->copy()->startOfMinute();
        $plans = $this->loadPlans($planIds);
        $engineers = $this->loadEngineers();

        $tasks = $plans->map(fn (PmPlan $plan) => $this->taskFor($plan, $now))->values()->all();
        $horizonEnd = $this->resolveHorizon($tasks, $now, $horizonEnd);

        $engineerData = $engineers
            ->map(fn (User $engineer) => $this->engineerData($engineer, $now, $horizonEnd))
            ->values()
            ->all();

        $baseline = $this->baselineSchedule($tasks, $now);
        $greedy = $this->greedySchedule($tasks, $engineerData);
        $bruteForce = count($tasks) <= 6 ? $this->bruteForceSchedule($tasks, $engineerData) : null;

        $baselineObjective = $this->objective($baseline);
        $greedyObjective = $this->objective($greedy);
        $bruteForceObjective = $bruteForce === null ? null : $this->objective($bruteForce);

        $optimalityGap = null;
        if ($bruteForceObjective !== null) {
            $optimalityGap = $bruteForceObjective > 0
                ? round((($greedyObjective - $bruteForceObjective) / $bruteForceObjective) * 100, 2)
                : ($greedyObjective === 0 ? 0.0 : null);
        }

        return [
            'as_of' => $now,
            'horizon_end' => $horizonEnd,
            'engineers' => $engineerData,
            'tasks' => $tasks,
            'baseline' => $baseline,
            'greedy' => $greedy,
            'brute_force' => $bruteForce,
            'comparison' => [
                'baseline_objective' => $baselineObjective,
                'greedy_objective' => $greedyObjective,
                'brute_force_objective' => $bruteForceObjective,
                'greedy_beats_baseline_by' => $baselineObjective - $greedyObjective,
                'optimality_gap_percent' => $optimalityGap,
                'brute_force_eligible' => count($tasks) <= 6,
            ],
        ];
    }

    public function objective(array $scheduled): int
    {
        $total = 0;
        foreach ($scheduled as $row) {
            if (($row['status'] ?? '') !== 'scheduled') {
                continue;
            }
            $total += (int) $row['tardiness_minutes'] * (int) $row['weight'];
        }

        return $total;
    }

    /** @return Collection<int, PmPlan> */
    private function loadPlans(array $planIds): Collection
    {
        $query = PmPlan::query()
            ->with(['asset.category', 'category'])
            ->active()
            ->whereNotNull('next_due_at');

        if ($planIds !== []) {
            $query->whereIn('id', $planIds);
        }

        $plans = $query->orderBy('next_due_at')->orderBy('id')->get();

        if ($planIds !== [] && $plans->count() !== count(array_unique($planIds))) {
            throw new InvalidArgumentException('One or more selected PM plans could not be scheduled.');
        }

        return $plans;
    }

    /** @return Collection<int, User> */
    private function loadEngineers(): Collection
    {
        return User::query()
            ->where('role', Role::ENGINEER)
            ->with(['authorizations.assetCategory', 'shifts'])
            ->orderBy('name')
            ->get();
    }

    /** @return array<string, mixed> */
    private function taskFor(PmPlan $plan, Carbon $now): array
    {
        $deferral = $this->deferrals->activeFor($plan, $now);
        $effectiveDue = $deferral?->approved_revised_due_at?->copy() ?? $plan->next_due_at?->copy();
        $categoryId = $plan->asset?->asset_category_id ?? $plan->asset_category_id;

        return [
            'plan' => $plan,
            'plan_id' => $plan->id,
            'name' => $plan->name,
            'target' => $plan->targetLabel(),
            'category_id' => (int) $categoryId,
            'category_name' => $plan->asset?->category?->name ?? $plan->category?->name ?? 'Unknown',
            'duration_minutes' => max(1, (int) $plan->duration_minutes),
            'weight' => max(1, (int) $plan->criticality_weight),
            'original_due_at' => $plan->next_due_at?->copy(),
            'effective_due_at' => $effectiveDue,
            'deferred' => $deferral !== null,
            'deferral_id' => $deferral?->id,
        ];
    }

    private function resolveHorizon(array $tasks, Carbon $now, ?Carbon $horizonEnd): Carbon
    {
        $latestDue = $now->getTimestamp();
        foreach ($tasks as $task) {
            $latestDue = max($latestDue, $task['effective_due_at']->getTimestamp());
        }
        $default = Carbon::createFromTimestamp($latestDue)->addDays(7)->endOfDay();
        $end = ($horizonEnd ?? $default)->copy();

        if ($end->lte($now)) {
            throw new InvalidArgumentException('The schedule horizon must end after the current time.');
        }

        return $end;
    }

    /** @return array<string, mixed> */
    private function engineerData(User $engineer, Carbon $from, Carbon $to): array
    {
        $authorizations = $engineer->authorizations
            ->filter(fn (OperatorAuthorization $auth) => $auth->valid_from->lte($to) && $auth->valid_to->gte($from))
            ->values();

        $windows = $this->availableWindows($engineer, $authorizations, $from, $to);

        return [
            'engineer' => $engineer,
            'engineer_id' => $engineer->id,
            'name' => $engineer->name,
            'category_ids' => $authorizations->pluck('asset_category_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'category_names' => $authorizations->map(fn ($auth) => $auth->assetCategory?->name)->filter()->unique()->values()->all(),
            'windows' => $windows,
            'available_minutes' => collect($windows)->sum(fn (array $window) => $this->minutesBetween($window['start'], $window['end'])),
        ];
    }

    /**
     * Engineer availability = roster shifts clipped to valid authorization
     * periods and to operating windows, merged into free intervals.
     *
     * @return array<int, array{start: Carbon, end: Carbon, category_ids: array<int,int>}>
     */
    private function availableWindows(User $engineer, Collection $authorizations, Carbon $from, Carbon $to): array
    {
        $intervals = [];

        foreach ($engineer->shifts as $shift) {
            $shiftStart = Carbon::instance($shift->start_time)->max($from);
            $shiftEnd = Carbon::instance($shift->end_time)->min($to);
            if ($shiftEnd->lte($shiftStart)) {
                continue;
            }

            $categoryIds = $authorizations
                ->filter(fn (OperatorAuthorization $auth) => $auth->valid_from->lt($shiftEnd) && $auth->valid_to->gt($shiftStart))
                ->pluck('asset_category_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($categoryIds === []) {
                continue;
            }

            foreach ($this->clipToOperatingWindows($shiftStart, $shiftEnd, $categoryIds) as $window) {
                $window['category_ids'] = $categoryIds;
                $intervals[] = $window;
            }
        }

        return $this->mergeWindows($intervals);
    }

    /** @return array<int, array{start: Carbon, end: Carbon, category_ids: array<int, int>}> */
    private function clipToOperatingWindows(Carbon $start, Carbon $end, array $categoryIds): array
    {
        $config = config('availability', []);
        $default = $config['default'] ?? ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '08:00', 'end' => '18:00'];
        $windows = [];
        $day = $start->copy()->startOfDay();

        while ($day->lt($end)) {
            $matching = collect($categoryIds)->map(function (int $categoryId) use ($config, $default) {
                $categoryName = $this->categoryName($categoryId);
                $schedule = array_merge($default, $categoryName ? ($config['categories'][$categoryName] ?? []) : []);
                $schedule['days'] = array_values(array_map('intval', $schedule['days'] ?? []));

                return $schedule;
            })->filter(fn (array $schedule) => in_array($day->isoWeekday(), $schedule['days'], true));

            foreach ($matching as $schedule) {
                $windowStart = $day->copy()->setTimeFromTimeString($schedule['start']);
                $windowEnd = $day->copy()->setTimeFromTimeString($schedule['end']);
                $clipStart = $windowStart->max($start);
                $clipEnd = $windowEnd->min($end);
                if ($clipEnd->gt($clipStart)) {
                    $windows[] = ['start' => $clipStart, 'end' => $clipEnd, 'category_ids' => $categoryIds];
                }
            }

            $day->addDay();
        }

        return $this->mergeWindows($windows);
    }

    /** @param array<int, array{start: Carbon, end: Carbon, category_ids?: array<int,int>}> $windows */
    private function mergeWindows(array $windows): array
    {
        usort($windows, function ($a, $b) {
            $cmp = $a['start']->getTimestamp() <=> $b['start']->getTimestamp();
            if ($cmp !== 0) {
                return $cmp;
            }

            return $a['end']->getTimestamp() <=> $b['end']->getTimestamp();
        });
        $merged = [];

        foreach ($windows as $window) {
            $lastIndex = count($merged) - 1;
            if ($lastIndex >= 0) {
                $last = $merged[$lastIndex];
                $sameCategories = $this->sameIntSets($last['category_ids'] ?? [], $window['category_ids'] ?? []);
                if ($sameCategories && $window['start']->lte($last['end'])) {
                    if ($window['end']->gt($last['end'])) {
                        $merged[$lastIndex]['end'] = $window['end']->copy();
                    }

                    continue;
                }
            }
            $merged[] = [
                'start' => $window['start']->copy(),
                'end' => $window['end']->copy(),
                'category_ids' => array_values(array_unique(array_map('intval', $window['category_ids'] ?? []))),
            ];
        }

        return array_values($merged);
    }

    private function sameIntSets(array $a, array $b): bool
    {
        $a = array_values(array_unique(array_map('intval', $a)));
        $b = array_values(array_unique(array_map('intval', $b)));
        sort($a);
        sort($b);

        return $a === $b;
    }

    private ?array $categoryNameCache = null;

    private function categoryName(int $categoryId): ?string
    {
        if ($this->categoryNameCache === null) {
            $this->categoryNameCache = AssetCategory::query()->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
        }

        return $this->categoryNameCache[$categoryId] ?? null;
    }

    // ---------------------------------------------------------------------
    // Baseline (naive, constraint-blind)
    // ---------------------------------------------------------------------

    /**
     * Naive baseline: earliest-due first, one engineer, sequential from now.
     * It ignores skills, roster and operating windows.
     */
    private function baselineSchedule(array $tasks, Carbon $now): array
    {
        $ordered = $this->sortTasks($tasks, 'edd');
        $cursor = $now->copy();
        $rows = [];

        foreach ($ordered as $task) {
            $start = $cursor->copy();
            $end = $start->copy()->addMinutes($task['duration_minutes']);
            $rows[] = $this->scheduledRow($task, 'Baseline engineer', null, $start, $end, 'Naive baseline: ignores skills, roster and windows.');
            $cursor = $end;
        }

        return $rows;
    }

    // ---------------------------------------------------------------------
    // Greedy (constraint-aware)
    // ---------------------------------------------------------------------

    private function greedySchedule(array $tasks, array $engineers): array
    {
        $ordered = $this->sortTasks($tasks, 'priority');
        $free = $this->engineerFreeMap($engineers);
        $rows = [];

        foreach ($ordered as $task) {
            $best = $this->bestPlacement($task, $engineers, $free);
            if ($best === null) {
                $rows[] = $this->unscheduledRow($task, $this->unscheduledReason($task, $engineers));

                continue;
            }
            $free[$best['engineer_id']] = $best['remaining_windows'];
            $rows[] = $this->scheduledRow($task, $best['engineer_name'], $best['engineer_id'], $best['start'], $best['end'], 'Greedy priority placement.');
        }

        return $rows;
    }

    // ---------------------------------------------------------------------
    // Brute force (exact for small n)
    // ---------------------------------------------------------------------

    private function bruteForceSchedule(array $tasks, array $engineers): array
    {
        $bestObjective = PHP_INT_MAX;
        $bestRows = null;
        $bestOrder = null;

        foreach ($this->permutations(array_values($tasks)) as $order) {
            [$possible, $objective, $rows] = $this->scheduleForOrder($order, $engineers, $bestObjective);
            if (! $possible) {
                continue;
            }

            $orderKey = array_map(fn ($task) => $task['plan_id'], $order);
            if ($objective < $bestObjective || ($objective === $bestObjective && ($bestOrder === null || $orderKey < $bestOrder))) {
                $bestObjective = $objective;
                $bestRows = $rows;
                $bestOrder = $orderKey;
            }
        }

        if ($bestRows === null) {
            $fallback = $this->greedySchedule($tasks, $engineers);
            foreach ($fallback as &$row) {
                if (($row['status'] ?? '') === 'unscheduled') {
                    $row['note'] = 'No fully feasible brute-force schedule; '.$row['note'];
                } else {
                    $row['note'] = 'No fully feasible brute-force schedule; greedy fallback shown.';
                }
            }
            unset($row);

            return $fallback;
        }

        foreach ($bestRows as &$row) {
            $row['note'] = 'Brute-force optimal placement.';
        }
        unset($row);

        return $bestRows;
    }

    /**
     * @return array{0: bool, 1: int, 2: array<int, array<string,mixed>>}
     */
    private function scheduleForOrder(array $order, array $engineers, int $bestObjective): array
    {
        $free = $this->engineerFreeMap($engineers);
        $rows = [];
        $objective = 0;

        foreach ($order as $task) {
            $best = $this->bestPlacement($task, $engineers, $free);
            if ($best === null) {
                return [false, PHP_INT_MAX, []];
            }
            $free[$best['engineer_id']] = $best['remaining_windows'];
            $row = $this->scheduledRow($task, $best['engineer_name'], $best['engineer_id'], $best['start'], $best['end'], 'Brute-force optimal placement.');
            $rows[] = $row;
            $objective += $row['weighted_tardiness'];
            if ($objective > $bestObjective) {
                // Cannot prune safely because later tasks may still add? objective only grows.
                // Keep searching only when not already worse; but we already exceeded.
                return [false, $objective, []];
            }
        }

        return [true, $objective, $rows];
    }

    private function permutations(array $items): array
    {
        if (count($items) <= 1) {
            return [$items];
        }
        $result = [];
        foreach ($items as $index => $item) {
            $rest = $items;
            array_splice($rest, $index, 1);
            foreach ($this->permutations($rest) as $perm) {
                array_unshift($perm, $item);
                $result[] = $perm;
            }
        }

        return $result;
    }

    private function engineerFreeMap(array $engineers): array
    {
        $map = [];
        foreach ($engineers as $engineer) {
            $map[$engineer['engineer_id']] = array_map(function (array $window) {
                return [
                    'start' => $window['start']->copy(),
                    'end' => $window['end']->copy(),
                    'category_ids' => $window['category_ids'],
                ];
            }, $engineer['windows']);
        }

        return $map;
    }

    private function bestPlacement(array $task, array $engineers, array $freeMap): ?array
    {
        $best = null;

        foreach ($engineers as $engineer) {
            if (! in_array($task['category_id'], $engineer['category_ids'], true)) {
                continue;
            }
            $candidate = $this->earliestFit($task, $engineer, $freeMap[$engineer['engineer_id']] ?? []);
            if ($candidate === null) {
                continue;
            }

            $score = $this->placementScore($task, $candidate['start'], $candidate['end'], $engineer['engineer_id']);
            if ($best === null || $score < $best['score']) {
                $best = [
                    'score' => $score,
                    'engineer_id' => $engineer['engineer_id'],
                    'engineer_name' => $engineer['name'],
                    'start' => $candidate['start'],
                    'end' => $candidate['end'],
                    'remaining_windows' => $candidate['remaining_windows'],
                ];
            }
        }

        return $best;
    }

    private function earliestFit(array $task, array $engineer, array $windows): ?array
    {
        foreach ($windows as $index => $window) {
            if (! in_array($task['category_id'], $window['category_ids'] ?? [], true)) {
                continue;
            }
            $start = $window['start']->copy();
            $end = $start->copy()->addMinutes($task['duration_minutes']);
            if ($end->gt($window['end'])) {
                continue;
            }

            $remaining = $windows;
            array_splice($remaining, $index, 1);
            if ($end->lt($window['end'])) {
                array_splice($remaining, $index, 0, [[
                    'start' => $end->copy(),
                    'end' => $window['end']->copy(),
                    'category_ids' => $window['category_ids'],
                ]]);
            }

            return ['start' => $start, 'end' => $end, 'remaining_windows' => array_values($remaining)];
        }

        return null;
    }

    /**
     * Lower is better. Primary: weighted tardiness. Secondary: earlier completion.
     */
    private function placementScore(array $task, Carbon $start, Carbon $end, int $engineerId): array
    {
        $tardiness = $this->tardinessMinutes($task, $end);
        $weighted = $tardiness * $task['weight'];

        return [$weighted, $end->getTimestamp(), $start->getTimestamp(), $engineerId];
    }

    private function unscheduledReason(array $task, array $engineers): string
    {
        $eligible = array_filter($engineers, fn (array $engineer) => in_array($task['category_id'], $engineer['category_ids'], true));
        if ($eligible === []) {
            return 'No authorized biomedical engineer is available for this asset category in the horizon.';
        }

        return 'No conflict-free roster/window slot is available before the horizon ends.';
    }

    private function sortTasks(array $tasks, string $mode): array
    {
        usort($tasks, function (array $a, array $b) use ($mode) {
            if ($mode === 'priority') {
                $cmp = $b['weight'] <=> $a['weight'];
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            $cmp = $a['effective_due_at']->getTimestamp() <=> $b['effective_due_at']->getTimestamp();
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $b['weight'] <=> $a['weight'];
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $a['duration_minutes'] <=> $b['duration_minutes'];
            if ($cmp !== 0) {
                return $cmp;
            }

            return $a['plan_id'] <=> $b['plan_id'];
        });

        return $tasks;
    }

    private function scheduledRow(array $task, string $engineerName, ?int $engineerId, Carbon $start, Carbon $end, string $note): array
    {
        $tardiness = $this->tardinessMinutes($task, $end);

        return [
            'status' => 'scheduled',
            'plan_id' => $task['plan_id'],
            'plan_name' => $task['name'],
            'target' => $task['target'],
            'category_name' => $task['category_name'],
            'engineer_id' => $engineerId,
            'engineer_name' => $engineerName,
            'start_at' => $start->copy(),
            'end_at' => $end->copy(),
            'duration_minutes' => $task['duration_minutes'],
            'weight' => $task['weight'],
            'original_due_at' => $task['original_due_at']?->copy(),
            'due_at' => $task['effective_due_at']->copy(),
            'deferred' => $task['deferred'],
            'tardiness_minutes' => $tardiness,
            'weighted_tardiness' => $tardiness * $task['weight'],
            'note' => $note,
        ];
    }

    private function unscheduledRow(array $task, string $reason): array
    {
        return [
            'status' => 'unscheduled',
            'plan_id' => $task['plan_id'],
            'plan_name' => $task['name'],
            'target' => $task['target'],
            'category_name' => $task['category_name'],
            'engineer_id' => null,
            'engineer_name' => 'Unscheduled',
            'start_at' => null,
            'end_at' => null,
            'duration_minutes' => $task['duration_minutes'],
            'weight' => $task['weight'],
            'original_due_at' => $task['original_due_at']?->copy(),
            'due_at' => $task['effective_due_at']->copy(),
            'deferred' => $task['deferred'],
            'tardiness_minutes' => 0,
            'weighted_tardiness' => 0,
            'note' => $reason,
        ];
    }

    private function tardinessMinutes(array $task, Carbon $completion): int
    {
        $due = $task['effective_due_at'];
        if (! $completion->gt($due)) {
            return 0;
        }

        return (int) $due->diffInMinutes($completion);
    }

    private function minutesBetween(Carbon $start, Carbon $end): int
    {
        return max(0, (int) $start->diffInMinutes($end));
    }
}
