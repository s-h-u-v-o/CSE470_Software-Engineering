<?php

namespace App\Services;

use App\Models\InAppReminder;
use App\Models\PmPlan;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Support\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\CarbonInterface;
use Illuminate\Support\Collection;

class ReminderService
{
    public function __construct(
        private PmDeferralService $deferrals,
        private PmService $pm,
        private SlaEngine $sla,
    ) {
    }

    public function sweep(?CarbonInterface $at = null): int
    {
        $at = Carbon::instance($at ?? now());

        return $this->remindForPm($at) + $this->remindForSlaBreaches($at);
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
                route('pm.plans'),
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
                    route('tickets.show', $ticket),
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
