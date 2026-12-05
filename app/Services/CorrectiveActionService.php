<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CorrectiveAction;
use App\Models\GapFinding;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Gaps\RepeatedFailuresRule;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CorrectiveActionService
{
    public function __construct(
        private AuditChainService $audit,
        private RepeatedFailuresRule $repeatedFailures,
    ) {
    }

    public function createFromFinding(
        GapFinding $finding,
        User $actor,
        User $owner,
        string $problemStatement,
        ?string $rootCause,
        string $plannedResponse,
    ): CorrectiveAction {
        Role::require($actor, 'create and assign corrective actions', Role::SUPERVISOR);
        if (!Role::is($owner, Role::ENGINEER)) {
            throw ValidationException::withMessages([
                'owner_id' => 'The corrective action owner must be a biomedical engineer.',
            ]);
        }
        if (trim($problemStatement) === '' || trim($plannedResponse) === '') {
            throw ValidationException::withMessages([
                'problem_statement' => 'A problem statement and planned response are required.',
            ]);
        }

        return DB::transaction(function () use ($finding, $actor, $owner, $problemStatement, $rootCause, $plannedResponse) {
            $assetId = (int) $finding->subject_id;
            $asset = Asset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
            $currentTicketIds = $this->repeatedFailures->currentTicketIds($assetId, now(), lockForUpdate: true);

            $lockedFinding = GapFinding::query()->whereKey($finding->id)->lockForUpdate()->firstOrFail();
            if (
                $lockedFinding->code !== 'G9'
                || $lockedFinding->subject_type !== 'asset'
                || (int) $lockedFinding->subject_id !== $assetId
                || $lockedFinding->resolved_at !== null
            ) {
                throw ValidationException::withMessages([
                    'finding_id' => 'This G9 finding is no longer open. Run a fresh gap scan.',
                ]);
            }

            $findingTicketIds = $this->ticketIdsFromFinding($lockedFinding);
            if (
                count($currentTicketIds) < $this->repeatedFailures->threshold()
                || $currentTicketIds !== $findingTicketIds
            ) {
                throw ValidationException::withMessages([
                    'finding_id' => 'The repeated-failure cohort changed. Run a fresh gap scan before creating an action.',
                ]);
            }

            if ($this->repeatedFailures->hasActionCovering($assetId, $currentTicketIds)) {
                throw ValidationException::withMessages([
                    'finding_id' => 'A corrective action already covers these failure tickets.',
                ]);
            }

            $action = CorrectiveAction::create([
                'asset_id' => $asset->id,
                'created_by' => $actor->id,
                'owner_id' => $owner->id,
                'problem_statement' => trim($problemStatement),
                'root_cause' => filled($rootCause) ? trim($rootCause) : null,
                'planned_response' => trim($plannedResponse),
                'status' => CorrectiveAction::STATUS_OPEN,
            ]);
            $action->tickets()->sync($currentTicketIds);
            $lockedFinding->update(['resolved_at' => now()]);

            $this->audit->append('corrective_action.created', [
                'asset_id' => (int) $asset->id,
                'owner_id' => (int) $owner->id,
                'ticket_ids' => $currentTicketIds,
                'status' => CorrectiveAction::STATUS_OPEN,
            ], $actor, $action);

            return $action;
        });
    }

    public function start(CorrectiveAction $action, User $actor): CorrectiveAction
    {
        return DB::transaction(function () use ($action, $actor) {
            $locked = CorrectiveAction::query()->whereKey($action->id)->lockForUpdate()->firstOrFail();
            $this->authorizeUpdate($locked, $actor);
            if ($locked->status !== CorrectiveAction::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'status' => 'Only an open corrective action can be started.',
                ]);
            }

            $locked->update([
                'status' => CorrectiveAction::STATUS_IN_PROGRESS,
                'started_at' => now(),
            ]);

            $this->audit->append('corrective_action.started', [
                'asset_id' => (int) $locked->asset_id,
                'owner_id' => (int) $locked->owner_id,
                'status' => CorrectiveAction::STATUS_IN_PROGRESS,
            ], $actor, $locked);

            return $locked->refresh();
        });
    }

    public function complete(CorrectiveAction $action, User $actor, string $outcome): CorrectiveAction
    {
        if (trim($outcome) === '') {
            throw ValidationException::withMessages([
                'outcome' => 'An outcome is required to complete a corrective action.',
            ]);
        }

        return DB::transaction(function () use ($action, $actor, $outcome) {
            $locked = CorrectiveAction::query()->whereKey($action->id)->lockForUpdate()->firstOrFail();
            $this->authorizeUpdate($locked, $actor);
            if ($locked->status !== CorrectiveAction::STATUS_IN_PROGRESS) {
                throw ValidationException::withMessages([
                    'status' => 'Only an in-progress corrective action can be completed.',
                ]);
            }

            $locked->update([
                'status' => CorrectiveAction::STATUS_COMPLETED,
                'outcome' => trim($outcome),
                'completed_at' => now(),
            ]);

            $this->audit->append('corrective_action.completed', [
                'asset_id' => (int) $locked->asset_id,
                'owner_id' => (int) $locked->owner_id,
                'status' => CorrectiveAction::STATUS_COMPLETED,
                'outcome' => trim($outcome),
            ], $actor, $locked);

            return $locked->refresh();
        });
    }

    private function ticketIdsFromFinding(GapFinding $finding): array
    {
        $ids = $finding->records['ticket_ids'] ?? null;
        if (!is_array($ids) || $ids === []) {
            throw ValidationException::withMessages([
                'finding_id' => 'The G9 finding does not contain its ticket cohort. Run a fresh gap scan.',
            ]);
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function authorizeUpdate(CorrectiveAction $action, User $actor): void
    {
        if (Role::is($actor, Role::SUPERVISOR)) {
            return;
        }

        Role::require($actor, 'update an assigned corrective action', Role::ENGINEER);
        if ((int) $action->owner_id !== (int) $actor->id) {
            throw new AuthorizationException('Only the assigned engineer or a supervisor can update this corrective action.');
        }
    }
}
