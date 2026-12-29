<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CalibrationRecord;
use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\User;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * F13: PM deferral approval workflow.
 *
 * A request snapshots the plan's current due date and proposes a later one.
 * Only a supervisor (not the requester) can approve or reject it. Approval
 * stores a separate `approved_revised_due_at`; `pm_plans.next_due_at` is never
 * edited by a deferral, so the original due date remains intact.
 *
 * A deferral cannot override a blocking calibration or safety condition: if the
 * plan's asset (or any asset in the plan's category) has a failed or expired
 * calibration/safety record at approval time, the approval is refused.
 */
class PmDeferralService
{
    /** Minimum reason length, mirrored by the HTTP validation. */
    public const MIN_REASON_LENGTH = 10;

    public function __construct(private AuditChainService $audit) {}

    /**
     * Submit a deferral request for a plan.
     *
     * The plan due date is snapshotted; nothing on the plan is changed. A plan
     * can have only one pending request and only one active approved deferral.
     */
    public function request(
        PmPlan $plan,
        User $requester,
        \DateTimeInterface $revisedDueAt,
        string $reason,
    ): PmDeferral {
        Role::require($requester, 'request a PM deferral', Role::ENGINEER, Role::SUPERVISOR, Role::ADMINISTRATOR);

        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => 'Give a reason of at least '.self::MIN_REASON_LENGTH.' characters.',
            ]);
        }

        $revised = Carbon::instance($revisedDueAt);

        return DB::transaction(function () use ($plan, $requester, $revised, $reason) {
            /** @var PmPlan $locked */
            $locked = PmPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->is_active) {
                throw new InvalidArgumentException('Inactive plans cannot be deferred.');
            }
            if ($locked->next_due_at === null) {
                throw new InvalidArgumentException('This plan has no due date to defer.');
            }
            if ($revised->lte($locked->next_due_at)) {
                throw new InvalidArgumentException(
                    'The revised due date must be after the original due date ('
                    .$locked->next_due_at->format('M d, Y H:i').').'
                );
            }
            if ($revised->lte(now())) {
                throw new InvalidArgumentException('The revised due date must be in the future.');
            }
            if ($this->pendingFor($locked) !== null) {
                throw new InvalidArgumentException('A deferral request is already pending for this plan.');
            }
            if ($this->activeFor($locked) !== null) {
                throw new InvalidArgumentException('An approved deferral is already active for this plan.');
            }

            $deferral = $locked->deferrals()->create([
                'status' => PmDeferral::STATUS_PENDING,
                'reason' => $reason,
                'original_due_at' => $locked->next_due_at,
                'requested_revised_due_at' => $revised,
                'requested_by' => $requester->id,
                'requested_at' => now(),
            ]);

            $this->audit->append('pm_deferral.requested', [
                'deferral_id' => $deferral->id,
                'pm_plan_id' => $locked->id,
                'original_due_at' => $locked->next_due_at->toIso8601String(),
                'requested_revised_due_at' => $revised->toIso8601String(),
                'reason' => $reason,
            ], $requester, $deferral);

            return $deferral->refresh();
        });
    }

    /**
     * Approve a pending request. The plan's stored due date is left untouched.
     */
    public function approve(PmDeferral $deferral, User $approver, ?string $note = null): PmDeferral
    {
        Role::require($approver, 'approve PM deferrals', Role::SUPERVISOR, Role::ADMINISTRATOR);

        return DB::transaction(function () use ($deferral, $approver, $note) {
            /** @var PmPlan $plan */
            $plan = PmPlan::query()->whereKey($deferral->pm_plan_id)->lockForUpdate()->firstOrFail();
            /** @var PmDeferral $locked */
            $locked = PmDeferral::query()->whereKey($deferral->getKey())->lockForUpdate()->firstOrFail();

            $this->assertPending($locked);
            $this->assertIndependent($locked, $approver);
            $this->assertPlanUnchanged($plan, $locked);

            if ($locked->requested_revised_due_at->lte(now())) {
                throw new InvalidArgumentException(
                    'The proposed revised date has already passed; ask for a new deferral.'
                );
            }

            $block = $this->blockingCalibrationFor($plan);
            if ($block !== null) {
                throw new InvalidArgumentException($this->blockingMessage($block));
            }

            $locked->update([
                'status' => PmDeferral::STATUS_APPROVED,
                'approved_revised_due_at' => $locked->requested_revised_due_at,
                'decided_by' => $approver->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            $this->audit->append('pm_deferral.approved', [
                'deferral_id' => $locked->id,
                'pm_plan_id' => $plan->id,
                'original_due_at' => $locked->original_due_at->toIso8601String(),
                'revised_due_at' => $locked->approved_revised_due_at->toIso8601String(),
                'decision_note' => $note,
            ], $approver, $locked);

            return $locked->refresh();
        });
    }

    /**
     * Reject a pending request. The plan's stored due date is unchanged.
     */
    public function reject(PmDeferral $deferral, User $approver, ?string $note = null): PmDeferral
    {
        Role::require($approver, 'reject PM deferrals', Role::SUPERVISOR, Role::ADMINISTRATOR);

        return DB::transaction(function () use ($deferral, $approver, $note) {
            /** @var PmPlan $plan */
            $plan = PmPlan::query()->whereKey($deferral->pm_plan_id)->lockForUpdate()->firstOrFail();
            /** @var PmDeferral $locked */
            $locked = PmDeferral::query()->whereKey($deferral->getKey())->lockForUpdate()->firstOrFail();

            $this->assertPending($locked);
            $this->assertIndependent($locked, $approver);

            $locked->update([
                'status' => PmDeferral::STATUS_REJECTED,
                'approved_revised_due_at' => null,
                'decided_by' => $approver->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);

            $this->audit->append('pm_deferral.rejected', [
                'deferral_id' => $locked->id,
                'pm_plan_id' => $plan->id,
                'original_due_at' => $locked->original_due_at->toIso8601String(),
                'requested_revised_due_at' => $locked->requested_revised_due_at->toIso8601String(),
                'decision_note' => $note,
            ], $approver, $locked);

            return $locked->refresh();
        });
    }

    /**
     * The approved deferral whose revised date still covers `at` and whose
     * original due date matches the plan's current stored due date.
     */
    public function activeFor(PmPlan $plan, ?\DateTimeInterface $at = null): ?PmDeferral
    {
        $at = $at === null ? now() : Carbon::instance($at);

        if ($plan->next_due_at === null) {
            return null;
        }

        return $plan->deferrals()
            ->covering($at)
            ->where('original_due_at', $plan->next_due_at)
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The latest approved deferral for the plan's current stored due date,
     * including one whose revised date has already passed.
     */
    private function latestApprovedFor(PmPlan $plan): ?PmDeferral
    {
        if ($plan->next_due_at === null) {
            return null;
        }

        return $plan->deferrals()
            ->where('status', PmDeferral::STATUS_APPROVED)
            ->whereNotNull('approved_revised_due_at')
            ->where('original_due_at', $plan->next_due_at)
            ->orderByDesc('decided_at')
            ->orderByDesc('id')
            ->first();
    }

    public function pendingFor(PmPlan $plan): ?PmDeferral
    {
        return $plan->deferrals()
            ->pending()
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->first();
    }

    public function latestFor(PmPlan $plan): ?PmDeferral
    {
        return $plan->deferrals()
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * UI-friendly view of the deferral state for one plan.
     *
     * @return array{
     *     state: string,
     *     active: ?PmDeferral,
     *     pending: ?PmDeferral,
     *     latest: ?PmDeferral,
     *     effective_due_at: ?Carbon,
     *     can_request: bool,
     *     request_block_reason: ?string
     * }
     */
    public function summaryFor(PmPlan $plan, ?\DateTimeInterface $at = null): array
    {
        $at = $at === null ? now() : Carbon::instance($at);
        $active = $this->activeFor($plan, $at);
        $latestApproved = $active ?? $this->latestApprovedFor($plan);
        $pending = $this->pendingFor($plan);
        $latest = $this->latestFor($plan);

        $state = 'none';
        if ($active !== null) {
            $state = 'deferred';
        } elseif ($pending !== null) {
            $state = 'pending';
        } elseif ($latest !== null && $plan->next_due_at !== null
            && $latest->original_due_at->equalTo($plan->next_due_at)) {
            $state = match ($latest->status) {
                PmDeferral::STATUS_APPROVED => 'expired',
                PmDeferral::STATUS_REJECTED => 'rejected',
                default => 'none',
            };
        }

        [$canRequest, $blockReason] = $this->requestEligibility($plan, $active, $pending);

        return [
            'state' => $state,
            'active' => $active,
            'pending' => $pending,
            'latest' => $latest,
            'effective_due_at' => $latestApproved?->approved_revised_due_at?->copy() ?? $plan->next_due_at?->copy(),
            'can_request' => $canRequest,
            'request_block_reason' => $blockReason,
        ];
    }

    /**
     * The first failed, expired or undated calibration/safety record that
     * blocks a deferral for the plan's asset or any asset in its category.
     *
     * @return array{asset: Asset, record: CalibrationRecord, reason: string}|null
     */
    public function blockingCalibrationFor(PmPlan $plan, ?\DateTimeInterface $at = null): ?array
    {
        $at = $at === null ? now() : Carbon::instance($at);
        $plan->loadMissing(['asset', 'category.assets']);

        $assets = $plan->asset !== null
            ? collect([$plan->asset])
            : ($plan->category?->assets ?? collect());

        foreach ($assets as $asset) {
            $latestByType = CalibrationRecord::query()
                ->where('asset_id', $asset->id)
                ->orderByDesc('checked_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('check_type');

            foreach ($latestByType as $records) {
                /** @var CalibrationRecord $record */
                $record = $records->first();

                if ($record->isFailed()) {
                    return ['asset' => $asset, 'record' => $record, 'reason' => 'failed'];
                }
                if ($record->valid_until === null) {
                    return ['asset' => $asset, 'record' => $record, 'reason' => 'missing_validity'];
                }
                if ($record->isExpiredAt($at)) {
                    return ['asset' => $asset, 'record' => $record, 'reason' => 'expired'];
                }
            }
        }

        return null;
    }

    /**
     * @param  array{asset: Asset, record: CalibrationRecord, reason: string}  $block
     */
    public function blockingMessage(array $block): string
    {
        $record = $block['record'];
        $when = match ($block['reason']) {
            'expired' => 'expired on '.$record->valid_until->format('M d, Y'),
            'missing_validity' => 'has no validity end date',
            default => 'failed on '.$record->checked_at->format('M d, Y'),
        };

        return sprintf(
            'Approval blocked: asset "%s" has a %s record that %s. A deferral cannot override a blocking calibration or safety condition.',
            $block['asset']->name,
            $record->check_type,
            $when,
        );
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    private function requestEligibility(PmPlan $plan, ?PmDeferral $active, ?PmDeferral $pending): array
    {
        if (! $plan->is_active) {
            return [false, 'Inactive plans cannot be deferred.'];
        }
        if ($plan->next_due_at === null) {
            return [false, 'This plan has no due date to defer.'];
        }
        if ($pending !== null) {
            return [false, 'A request is already pending approval.'];
        }
        if ($active !== null) {
            return [false, 'An approved deferral is already active.'];
        }

        return [true, null];
    }

    private function assertPending(PmDeferral $deferral): void
    {
        if (! $deferral->isPending()) {
            throw new InvalidArgumentException(
                "Deferral #{$deferral->id} has already been {$deferral->status}."
            );
        }
    }

    /** Separation of duties: the person who asked cannot decide their own request. */
    private function assertIndependent(PmDeferral $deferral, User $approver): void
    {
        if ($deferral->requested_by !== null && (int) $deferral->requested_by === (int) $approver->id) {
            throw new AuthorizationException('The requester cannot approve or reject their own deferral.');
        }
    }

    /** A completion after the request makes the approved date stale. */
    private function assertPlanUnchanged(PmPlan $plan, PmDeferral $deferral): void
    {
        if (! $plan->is_active) {
            throw new InvalidArgumentException('The plan is no longer active.');
        }
        if ($plan->next_due_at === null || ! $plan->next_due_at->equalTo($deferral->original_due_at)) {
            throw new InvalidArgumentException(
                'The plan due date changed after this request; ask for a new deferral.'
            );
        }
    }
}
