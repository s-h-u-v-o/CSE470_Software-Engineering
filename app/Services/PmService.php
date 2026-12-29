<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\PmPlan;
use App\Models\PmPlanVersion;
use App\Models\User;
use App\Support\Role;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * F12: PM plans with interval versions and a due engine.
 *
 * A plan holds a stored `next_due_at` snapshot. The engine computes that
 * snapshot from the last completed PM plus the interval version that was in
 * effect at that completion instant. Adding a new interval version appends an
 * immutable row and leaves every existing due date untouched, so past due
 * dates are never rewritten.
 */
class PmService
{
    public function __construct(private AuditChainService $audit)
    {
    }

    public const STATE_OVERDUE = 'overdue';

    public const STATE_DUE_SOON = 'due_soon';

    public const STATE_SCHEDULED = 'scheduled';

    public const STATE_NO_DUE_DATE = 'no_due_date';

    public const STATE_INACTIVE = 'inactive';

    /** Window, in minutes, used by the UI to flag a plan as due soon. */
    public const DUE_SOON_MINUTES = 7 * 24 * 60;

    /**
     * Create a plan and its first interval version.
     *
     * When a last completion is supplied, the first due date is that
     * completion plus the interval. Otherwise the plan is anchored at its
     * effective time, so the first PM is due one interval after the plan
     * starts.
     */
    public function createPlan(
        ?Asset $asset,
        ?AssetCategory $category,
        string $name,
        int $intervalDays,
        ?DateTimeInterface $effectiveFrom = null,
        ?DateTimeInterface $lastCompletedAt = null,
        ?int $createdBy = null,
        ?string $notes = null,
        int $durationMinutes = 60,
        int $criticalityWeight = 1,
        ?User $actor = null,
    ): PmPlan {
        if ($actor !== null) {
            Role::require($actor, 'create PM plans', Role::ENGINEER, Role::SUPERVISOR, Role::ADMINISTRATOR);
        }

        $this->assertTarget($asset, $category);
        $this->assertInterval($intervalDays);
        $this->assertPositive($durationMinutes, 'duration');
        $this->assertPositive($criticalityWeight, 'criticality weight');

        $lastCompleted = $lastCompletedAt === null ? null : Carbon::instance($lastCompletedAt);

        if ($effectiveFrom === null) {
            $effective = $lastCompleted?->copy() ?? now();
        } else {
            $effective = Carbon::instance($effectiveFrom);
        }

        if ($lastCompleted !== null && $lastCompleted->lt($effective)) {
            throw new InvalidArgumentException(
                'The last completed PM cannot be before the first interval version takes effect.'
            );
        }

        return DB::transaction(function () use ($asset, $category, $name, $intervalDays, $effective, $lastCompleted, $createdBy, $notes, $durationMinutes, $criticalityWeight, $actor) {
            $plan = PmPlan::create([
                'asset_id' => $asset === null ? null : (int) $asset->getKey(),
                'asset_category_id' => $category === null ? null : (int) $category->getKey(),
                'name' => $name,
                'duration_minutes' => $durationMinutes,
                'criticality_weight' => $criticalityWeight,
                'is_active' => true,
                'created_by' => $createdBy,
            ]);

            $version = $plan->versions()->create([
                'version_number' => 1,
                'interval_days' => $intervalDays,
                'effective_from' => $effective,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $anchor = $lastCompleted ?? $effective;
            $plan->last_completed_at = $lastCompleted;
            $plan->due_version_id = $version->id;
            $plan->next_due_at = $this->computeDueAt($anchor, $version);
            $plan->save();

            $plan->refresh();
            $this->audit->append('pm.plan_created', [
                'plan_id' => (int) $plan->getKey(),
                'target_type' => $asset ? 'asset' : 'category',
                'target_id' => (int) ($asset?->getKey() ?? $category?->getKey()),
                'name' => $plan->name,
                'interval_version_id' => (int) $version->getKey(),
                'interval_days' => $intervalDays,
                'next_due_at' => $plan->next_due_at?->toIso8601String(),
            ], $actor, $plan);

            return $plan;
        });
    }

    /**
     * Append a new interval version. Existing due dates are not rewritten.
     */
    public function addVersion(
        PmPlan $plan,
        int $intervalDays,
        ?DateTimeInterface $effectiveFrom = null,
        ?int $createdBy = null,
        ?string $notes = null,
        ?User $actor = null,
    ): PmPlanVersion {
        if ($actor !== null) {
            Role::require($actor, 'add PM interval versions', Role::ENGINEER, Role::SUPERVISOR, Role::ADMINISTRATOR);
        }

        $this->assertInterval($intervalDays);

        $effective = $effectiveFrom === null ? now() : Carbon::instance($effectiveFrom);

        return DB::transaction(function () use ($plan, $intervalDays, $effective, $createdBy, $notes, $actor) {
            /** @var PmPlan $locked */
            $locked = PmPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $latest = $this->latestVersion($locked);

            if ($latest !== null && $effective->lte($latest->effective_from)) {
                throw new InvalidArgumentException(
                    'A new interval version must take effect after the latest version ('
                    .$latest->effective_from->toDateTimeString().').'
                );
            }

            $version = $locked->versions()->create([
                'version_number' => $latest === null ? 1 : $latest->version_number + 1,
                'interval_days' => $intervalDays,
                'effective_from' => $effective,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $this->audit->append('pm.plan_version_added', [
                'plan_id' => (int) $locked->getKey(),
                'version_id' => (int) $version->getKey(),
                'version_number' => (int) $version->version_number,
                'interval_days' => $intervalDays,
                'effective_from' => $effective->toIso8601String(),
            ], $actor, $version);

            return $version;
        });
    }

    /**
     * Record a completed PM and advance the due date.
     *
     * The interval version is selected at the completion instant, so a
     * backdated completion still uses the interval that was effective then.
     */
    public function complete(PmPlan $plan, ?DateTimeInterface $completedAt = null, ?User $actor = null): PmPlan
    {
        if ($actor !== null) {
            Role::require($actor, 'complete PM plans', Role::ENGINEER, Role::SUPERVISOR, Role::ADMINISTRATOR);
        }

        $completed = $completedAt === null ? now() : Carbon::instance($completedAt);

        return DB::transaction(function () use ($plan, $completed, $actor) {
            /** @var PmPlan $locked */
            $locked = PmPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $version = $this->versionApplicableAt($locked, $completed);

            if ($version === null) {
                throw new InvalidArgumentException(
                    'No interval version is effective at '.$completed->toDateTimeString().'.'
                );
            }

            $previousDueAt = $locked->next_due_at?->toIso8601String();
            $locked->last_completed_at = $completed;
            $locked->due_version_id = $version->id;
            $locked->next_due_at = $this->computeDueAt($completed, $version);
            $locked->save();

            $this->audit->append('pm.plan_completed', [
                'plan_id' => (int) $locked->getKey(),
                'completed_at' => $completed->toIso8601String(),
                'previous_due_at' => $previousDueAt,
                'next_due_at' => $locked->next_due_at->toIso8601String(),
                'due_version_id' => (int) $version->getKey(),
            ], $actor, $locked);

            return $locked->refresh();
        });
    }

    /**
     * Pure due-date computation: last PM (or plan anchor) plus the interval.
     */
    public function dueAtFrom(DateTimeInterface $anchor, int $intervalDays): Carbon
    {
        $this->assertInterval($intervalDays);

        return Carbon::instance($anchor)->copy()->addDays($intervalDays);
    }

    public function computeDueAt(DateTimeInterface $anchor, PmPlanVersion $version): Carbon
    {
        return $this->dueAtFrom($anchor, $version->interval_days);
    }

    /**
     * The version in effect at a given instant. Ties cannot occur because new
     * versions must be effective strictly after the previous one.
     */
    public function versionApplicableAt(PmPlan $plan, DateTimeInterface $at): ?PmPlanVersion
    {
        $at = Carbon::instance($at);

        return $plan->versions()
            ->reorder()
            ->where('effective_from', '<=', $at)
            ->orderByDesc('effective_from')
            ->orderByDesc('version_number')
            ->first();
    }

    public function latestVersion(PmPlan $plan): ?PmPlanVersion
    {
        return $plan->versions()
            ->reorder()
            ->orderByDesc('version_number')
            ->first();
    }

    /**
     * Classify the stored due date without changing it.
     */
    public function statusFor(PmPlan $plan, ?DateTimeInterface $at = null): array
    {
        $at = $at === null ? now() : Carbon::instance($at);

        if ($plan->next_due_at === null) {
            return [
                'state' => self::STATE_NO_DUE_DATE,
                'overdue' => false,
                'due_at' => null,
                'minutes_until_due' => null,
            ];
        }

        $seconds = $plan->next_due_at->getTimestamp() - $at->getTimestamp();
        $minutes = $seconds >= 0
            ? intdiv($seconds, 60)
            : -intdiv(-$seconds + 59, 60);

        if (! $plan->is_active) {
            $state = self::STATE_INACTIVE;
        } elseif ($minutes < 0) {
            $state = self::STATE_OVERDUE;
        } elseif ($minutes <= self::DUE_SOON_MINUTES) {
            $state = self::STATE_DUE_SOON;
        } else {
            $state = self::STATE_SCHEDULED;
        }

        return [
            'state' => $state,
            'overdue' => $minutes < 0,
            'due_at' => $plan->next_due_at->copy(),
            'minutes_until_due' => $minutes,
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertTarget(?Asset $asset, ?AssetCategory $category): void
    {
        if (($asset === null) === ($category === null)) {
            throw new InvalidArgumentException(
                'A PM plan must target exactly one asset or one asset category.'
            );
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertInterval(int $intervalDays): void
    {
        if ($intervalDays < 1) {
            throw new InvalidArgumentException('A PM interval must be at least one day.');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertPositive(int $value, string $field): void
    {
        if ($value < 1) {
            throw new InvalidArgumentException('A PM '.$field.' must be at least 1.');
        }
    }
}
