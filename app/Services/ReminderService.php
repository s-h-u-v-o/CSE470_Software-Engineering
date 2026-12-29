<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CorrectiveAction;
use App\Models\CustodyTransfer;
use App\Models\GapFinding;
use App\Models\InAppReminder;
use App\Models\OperatorAuthorization;
use App\Models\PartsRequisition;
use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Models\WarrantyTerm;
use App\Support\Role;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ReminderService
{
    public function __construct(
        private PmDeferralService $deferrals,
        private PmService $pm,
        private SlaEngine $sla,
        private ReadinessService $readiness,
    ) {
    }

    /**
     * Core F27 sweep: PM due/overdue reminders and SLA breach reminders.
     */
    public function sweep(?CarbonInterface $at = null): int
    {
        $at = Carbon::instance($at ?? now());

        return $this->remindForPm($at) + $this->remindForSlaBreaches($at);
    }

    /**
     * Additional deduplicated in-app alerts covering every application role.
     */
    public function sweepRoleNotifications(?CarbonInterface $at = null): int
    {
        $at = Carbon::instance($at ?? now());

        return $this->remindForPendingDeferrals($at)
            + $this->remindForAssignedCorrectiveActions($at)
            + $this->remindForCustodyTransfers($at)
            + $this->remindForStoreKeeper($at)
            + $this->remindForAdminAndAuditor($at)
            + $this->remindForDepartmentUsers($at);
    }

    /**
     * Run both core F27 reminders and role-specific operational alerts.
     */
    public function sweepAll(?CarbonInterface $at = null): int
    {
        $at = Carbon::instance($at ?? now());

        return $this->sweep($at) + $this->sweepRoleNotifications($at);
    }

    private function remindForPm(Carbon $at): int
    {
        $recipients = User::query()
            ->whereIn('role', [Role::ENGINEER, Role::SUPERVISOR])
            ->orderBy('id')
            ->get();
        if ($recipients->isEmpty()) {
            return 0;
        }

        $count = 0;
        $horizon = $at->copy()->addMinutes(PmService::DUE_SOON_MINUTES);
        $plans = PmPlan::query()
            ->active()
            ->whereNotNull('next_due_at')
            ->with(['asset', 'category'])
            ->orderBy('id')
            ->get();

        foreach ($plans as $plan) {
            $effectiveDueAt = $this->deferrals->summaryFor($plan, $at)['effective_due_at'];
            if ($effectiveDueAt === null || $effectiveDueAt->gt($horizon)) {
                continue;
            }

            $kind = $effectiveDueAt->lt($at) ? 'pm_overdue' : 'pm_due_soon';
            $dueIdentity = $effectiveDueAt->toISOString();
            $dueLabel = $effectiveDueAt->format('M d, Y H:i');
            $target = $plan->targetLabel();
            $title = $kind === 'pm_overdue' ? 'Preventive maintenance overdue' : 'Preventive maintenance due soon';
            $message = "{$plan->name} for {$target} is "
                .($kind === 'pm_overdue' ? 'overdue' : 'due soon')
                ." (due {$dueLabel}).";

            $count += $this->storeForUsers(
                $recipients,
                $kind,
                'pm_plan',
                (int) $plan->getKey(),
                $dueIdentity,
                $title,
                $message,
                route('pm.plans', [], false),
                $at,
            );
        }

        return $count;
    }

    private function remindForSlaBreaches(Carbon $at): int
    {
        $count = 0;
        $tickets = Ticket::query()
            ->whereNotNull('severity')
            ->where('state', '!=', 'closed')
            ->with(['asset', 'assignee'])
            ->orderBy('id')
            ->get();

        foreach ($tickets as $ticket) {
            $clocks = $this->sla->evaluate($ticket, $at);
            foreach (['response', 'resolution'] as $clock) {
                $result = $clocks[$clock];
                if (! $result['breached']) {
                    continue;
                }

                $escalation = TicketEscalation::query()
                    ->where('ticket_id', $ticket->getKey())
                    ->where('clock', $clock)
                    ->orderByDesc('level')
                    ->first();
                $level = $escalation?->level ?? 1;
                $role = $escalation?->to_role ?? config('escalation.chain.0', Role::SUPERVISOR);
                $recipients = User::query()
                    ->where(function ($query) use ($ticket, $role) {
                        if ($ticket->assigned_to !== null) {
                            $query->whereKey($ticket->assigned_to)->orWhere('role', $role);
                        } else {
                            $query->where('role', $role);
                        }
                    })
                    ->orderBy('id')
                    ->get();

                $assetName = $ticket->asset?->name ?? 'Unknown asset';
                $target = $result['target_minutes'];
                $message = "The {$clock} SLA for ticket #{$ticket->getKey()} ({$assetName}) "
                    ."was breached: {$result['elapsed_minutes']} of {$target} minutes.";

                $count += $this->storeForUsers(
                    $recipients,
                    'sla_breach',
                    'ticket',
                    (int) $ticket->getKey(),
                    "{$clock}:{$target}:{$level}",
                    "SLA {$clock} breach — Ticket #{$ticket->getKey()}",
                    $message,
                    route('tickets.show', $ticket, false),
                    $at,
                );
            }
        }

        return $count;
    }

    private function remindForPendingDeferrals(Carbon $at): int
    {
        $approvers = User::query()
            ->whereIn('role', [Role::SUPERVISOR, Role::ADMINISTRATOR])
            ->orderBy('id')
            ->get();
        if ($approvers->isEmpty()) {
            return 0;
        }

        $count = 0;
        $deferrals = PmDeferral::query()
            ->pending()
            ->with(['plan.asset', 'plan.category', 'requester'])
            ->orderBy('id')
            ->get();

        foreach ($deferrals as $deferral) {
            $recipients = $approvers->reject(fn (User $user) => (int) $user->getKey() === (int) $deferral->requested_by);
            if ($recipients->isEmpty()) {
                continue;
            }

            $planName = $deferral->plan?->name ?? "Plan #{$deferral->pm_plan_id}";
            $requesterName = $deferral->requester?->name ?? 'Unknown';
            $count += $this->storeForUsers(
                $recipients,
                'pm_deferral_pending',
                'pm_deferral',
                (int) $deferral->getKey(),
                'pending',
                "PM deferral awaiting decision — #{$deferral->getKey()}",
                "{$requesterName} requested a deferral for {$planName}.",
                route('pm.plans', [], false),
                $at,
            );
        }

        return $count;
    }

    private function remindForAssignedCorrectiveActions(Carbon $at): int
    {
        $count = 0;
        $actions = CorrectiveAction::query()
            ->whereIn('status', [CorrectiveAction::STATUS_OPEN, CorrectiveAction::STATUS_IN_PROGRESS])
            ->with(['asset', 'owner'])
            ->orderBy('id')
            ->get();

        foreach ($actions as $action) {
            if (! $action->owner) {
                continue;
            }

            $assetName = $action->asset?->name ?? "Asset #{$action->asset_id}";
            $statusLabel = str_replace('_', ' ', $action->status);
            $count += $this->storeForUsers(
                collect([$action->owner]),
                'corrective_action',
                'corrective_action',
                (int) $action->getKey(),
                $action->status,
                "Corrective action #{$action->getKey()} ({$statusLabel})",
                "You are assigned to corrective action #{$action->getKey()} for {$assetName}: {$action->problem_statement}",
                route('corrective-actions.index', [], false),
                $at,
            );
        }

        return $count;
    }

    private function remindForCustodyTransfers(Carbon $at): int
    {
        $count = 0;
        $transfers = CustodyTransfer::query()
            ->where('status', CustodyTransfer::STATUS_PENDING)
            ->with(['asset', 'sender', 'receiver'])
            ->orderBy('id')
            ->get();

        foreach ($transfers as $transfer) {
            $assetName = $transfer->asset?->name ?? "Asset #{$transfer->asset_id}";

            if ($transfer->sender && $transfer->sender_confirmed_at === null) {
                $count += $this->storeForUsers(
                    collect([$transfer->sender]),
                    'custody_transfer',
                    'custody_transfer',
                    (int) $transfer->getKey(),
                    'sender_confirm',
                    "Custody handover confirmation needed — #{$transfer->getKey()}",
                    "Confirm as sender to transfer {$assetName} to {$transfer->receiver?->name}.",
                    route('custody-transfers.index', [], false),
                    $at,
                );
            }

            if ($transfer->receiver && $transfer->receiver_confirmed_at === null) {
                $count += $this->storeForUsers(
                    collect([$transfer->receiver]),
                    'custody_transfer',
                    'custody_transfer',
                    (int) $transfer->getKey(),
                    'receiver_confirm',
                    "Custody handover confirmation needed — #{$transfer->getKey()}",
                    "Confirm as receiver to accept {$assetName} from {$transfer->sender?->name}.",
                    route('custody-transfers.index', [], false),
                    $at,
                );
            }
        }

        return $count;
    }

    private function remindForStoreKeeper(Carbon $at): int
    {
        $storeKeepers = User::query()->where('role', Role::STORE_KEEPER)->orderBy('id')->get();
        if ($storeKeepers->isEmpty()) {
            return 0;
        }

        $count = 0;

        $openParts = PartsRequisition::query()->where('status', 'requested')->with('ticket.asset')->orderBy('id')->get();
        foreach ($openParts as $req) {
            $assetName = $req->ticket?->asset?->name ?? "Ticket #{$req->ticket_id}";
            $count += $this->storeForUsers(
                $storeKeepers,
                'parts_pending',
                'parts_requisition',
                (int) $req->getKey(),
                'requested',
                "Spare parts requisition pending — #{$req->getKey()}",
                "{$req->quantity} × {$req->part_name} requested for {$assetName} (ticket #{$req->ticket_id}).",
                route('parts.index', [], false),
                $at,
            );
        }

        $cratedAssets = Asset::query()->where('lifecycle_state', 'received_crated')->orderBy('id')->get();
        foreach ($cratedAssets as $asset) {
            $count += $this->storeForUsers(
                $storeKeepers,
                'asset_crated',
                'asset',
                (int) $asset->getKey(),
                'received_crated',
                "Equipment waiting in crate — {$asset->name}",
                "{$asset->name} ({$asset->serial_number}) is still received/crated and has not been installed.",
                route('assets.index', [], false),
                $at,
            );
        }

        return $count;
    }

    private function remindForAdminAndAuditor(Carbon $at): int
    {
        $count = 0;

        $openFindingCount = GapFinding::query()->whereNull('resolved_at')->count();
        if ($openFindingCount > 0) {
            $findingRecipients = User::query()
                ->whereIn('role', [Role::ADMINISTRATOR, Role::AUDITOR])
                ->orderBy('id')
                ->get();

            if ($findingRecipients->isNotEmpty()) {
                $count += $this->storeForUsers(
                    $findingRecipients,
                    'gap_findings_open',
                    'gap_finding',
                    0,
                    "open:{$openFindingCount}",
                    "{$openFindingCount} open gap finding(s) detected",
                    "The gap detector currently reports {$openFindingCount} unresolved compliance or workflow finding(s). Review them in Gap Findings.",
                    route('findings.index', [], false),
                    $at,
                );
            }
        }

        $admins = User::query()->where('role', Role::ADMINISTRATOR)->orderBy('id')->get();
        if ($admins->isNotEmpty()) {
            $expiringTerms = WarrantyTerm::query()
                ->with('asset')
                ->where('end_date', '>=', $at->toDateString())
                ->where('end_date', '<=', $at->copy()->addDays(30)->toDateString())
                ->orderBy('id')
                ->get();

            foreach ($expiringTerms as $term) {
                $assetName = $term->asset?->name ?? "Asset #{$term->asset_id}";
                $count += $this->storeForUsers(
                    $admins,
                    'warranty_expiring',
                    'warranty_term',
                    (int) $term->getKey(),
                    (string) $term->end_date,
                    "Warranty/AMC expiring soon — {$assetName}",
                    strtoupper($term->term_type)." from {$term->provider_name} for {$assetName} ends on {$term->end_date}.",
                    route('assets.show', $term->asset_id, false),
                    $at,
                );
            }
        }

        return $count;
    }

    private function remindForDepartmentUsers(Carbon $at): int
    {
        $deptUsers = User::query()
            ->where('role', Role::DEPARTMENT_USER)
            ->orderBy('id')
            ->get();
        if ($deptUsers->isEmpty()) {
            return 0;
        }

        $count = 0;

        // 1. Open tickets reported by a department user.
        $reportedTickets = Ticket::query()
            ->whereIn('reported_by', $deptUsers->pluck('id'))
            ->where('state', '!=', 'closed')
            ->with(['asset', 'reporter'])
            ->orderBy('id')
            ->get();

        foreach ($reportedTickets as $ticket) {
            if (! $ticket->reporter) {
                continue;
            }
            $assetName = $ticket->asset?->name ?? "Asset #{$ticket->asset_id}";
            $stateLabel = str_replace('_', ' ', $ticket->state);
            $count += $this->storeForUsers(
                collect([$ticket->reporter]),
                'ticket_update',
                'ticket',
                (int) $ticket->getKey(),
                "state:{$ticket->state}",
                "Your ticket #{$ticket->getKey()} is {$stateLabel}",
                "Reported fault on {$assetName} is currently '{$stateLabel}'.",
                route('tickets.show', $ticket, false),
                $at,
            );
        }

        // 2. Unavailability alerts for assets in a department user's authorized categories.
        $activeAuths = OperatorAuthorization::query()
            ->whereIn('user_id', $deptUsers->pluck('id'))
            ->where('valid_from', '<=', $at)
            ->where('valid_to', '>=', $at)
            ->with('user')
            ->get()
            ->groupBy('asset_category_id');

        if ($activeAuths->isNotEmpty()) {
            $assets = Asset::query()
                ->whereIn('asset_category_id', $activeAuths->keys())
                ->where('lifecycle_state', 'commissioned')
                ->with(['commissioningChecklists', 'tickets', 'holds'])
                ->orderBy('id')
                ->get();

            foreach ($assets as $asset) {
                $status = $this->readiness->for($asset, $at);
                if ($status['technically_ready']) {
                    continue;
                }

                $recipients = $activeAuths->get($asset->asset_category_id, collect())
                    ->pluck('user')
                    ->filter();
                if ($recipients->isEmpty()) {
                    continue;
                }

                $stateLabel = str_replace('_', ' ', $status['state']);
                $reason = $status['blocker'] ?: 'Check Service Readiness for details.';
                $count += $this->storeForUsers(
                    $recipients,
                    'asset_unavailable',
                    'asset',
                    (int) $asset->getKey(),
                    "state:{$status['state']}",
                    "Equipment unavailable — {$asset->name}",
                    "{$asset->name} is currently {$stateLabel}: {$reason}",
                    route('readiness.dashboard', [], false),
                    $at,
                );
            }
        }

        return $count;
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function storeForUsers(
        Collection $recipients,
        string $kind,
        string $sourceType,
        int $sourceId,
        string $identity,
        string $title,
        string $message,
        string $url,
        Carbon $at,
    ): int {
        $created = 0;

        foreach ($recipients->unique('id') as $recipient) {
            $key = hash('sha256', implode('|', [
                $recipient->getKey(),
                $kind,
                $sourceType,
                $sourceId,
                $identity,
            ]));

            $reminder = InAppReminder::query()->firstOrCreate(
                ['dedupe_key' => $key],
                [
                    'user_id' => $recipient->getKey(),
                    'kind' => $kind,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'title' => $title,
                    'message' => $message,
                    'url' => $url,
                    'created_at' => $at,
                    'updated_at' => $at,
                ],
            );
            $created += $reminder->wasRecentlyCreated ? 1 : 0;
        }

        return $created;
    }
}
