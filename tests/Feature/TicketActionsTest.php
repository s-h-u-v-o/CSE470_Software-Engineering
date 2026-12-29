<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\SlaPause;
use App\Models\Ticket;
use App\Models\TicketRepairCloseout;
use App\Models\User;
use App\Services\SlaEngine;
use App\Services\TicketActions;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The ticket page offers an action exactly when the services accept it, for every state and every role. */
class TicketActionsTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = ['triage', 'claim', 'assign', 'repaired', 'await_parts', 'await_vendor', 'resume_work',
        'verify_pass', 'verify_fail', 'close', 'pause_sla', 'resume_sla', 'reclassify'];

    public static function situations(): array
    {
        $cases = [];
        foreach (array_keys(TicketService::TRANSITIONS) as $state) {
            $cases[$state] = [$state, 'critical', false];
        }
        foreach (TicketService::WAITING_STATES as $state) {
            $cases["{$state}, SLA paused"] = [$state, 'critical', true];
            $cases["{$state}, pause not allowed by policy"] = [$state, 'minor', false];
        }

        return $cases;
    }

    #[DataProvider('situations')]
    public function test_offered_actions_are_exactly_the_accepted_ones(string $state, string $severity, bool $paused): void
    {
        $people = ['assigned engineer' => $this->user(Role::ENGINEER), 'other engineer' => $this->user(Role::ENGINEER)];
        foreach (array_diff(Role::ALL, [Role::ENGINEER]) as $role) {
            $people[$role] = $this->user($role);
        }
        $ticket = $this->ticketIn($state, $severity, $people['assigned engineer'], $paused, $people[Role::SUPERVISOR]);
        // A third engineer, because an engineer who assigns a ticket to themselves is offered "claim" instead.
        $assignee = $this->user(Role::ENGINEER);

        foreach ($people as $who => $user) {
            $offered = app(TicketActions::class)->availableTo($user, $ticket, app(SlaEngine::class)->evaluate($ticket));
            $accepted = array_filter(self::ACTIONS, fn (string $action) => $this->isAccepted($action, $ticket, $user, $assignee));

            $this->assertEqualsCanonicalizing(array_values($accepted), $offered, "{$who} on a ticket that is {$state}");
        }
    }

    public function test_supervisor_who_submitted_closeout_is_not_offered_verification(): void
    {
        $engineer = $this->user(Role::ENGINEER);
        $supervisor = $this->user(Role::SUPERVISOR);
        $ticket = $this->ticketIn('repaired', 'critical', $engineer, false, $supervisor);
        $ticket->repairCloseouts()->create([
            'repairer_id' => $supervisor->id,
            'checklist' => array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), true),
            'submitted_at' => now(),
        ]);

        $actions = app(TicketActions::class)->availableTo(
            $supervisor,
            $ticket,
            app(SlaEngine::class)->evaluate($ticket)
        );

        $this->assertNotContains('verify_pass', $actions);
        $this->assertNotContains('verify_fail', $actions);
    }

    /** Try the action for real, then undo it. */
    private function isAccepted(string $action, Ticket $ticket, User $user, User $assignee): bool
    {
        $tickets = app(TicketService::class);
        $sla = app(SlaEngine::class);
        $ticket = $ticket->fresh();

        DB::beginTransaction();
        try {
            match ($action) {
                'triage' => $tickets->triage($ticket, $user, 'major'),
                'claim' => $tickets->claim($ticket, $user),
                'assign' => $tickets->assign($ticket, $user, $assignee),
                'repaired' => $tickets->markRepaired(
                    $ticket,
                    $user,
                    array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), true)
                ),
                'await_parts' => $tickets->awaitParts($ticket, $user, 'reason'),
                'await_vendor' => $tickets->awaitVendor($ticket, $user, 'reason'),
                'resume_work' => $tickets->resumeWork($ticket, $user),
                'verify_pass' => $tickets->verify($ticket, $user, true),
                'verify_fail' => $tickets->verify($ticket, $user, false, 'reason'),
                'close' => $tickets->close($ticket, $user),
                'pause_sla' => $sla->pause($ticket, $user, 'parts_on_order'),
                'resume_sla' => $sla->resume($ticket, $user),
                'reclassify' => $tickets->reclassify($ticket, $user, 'major', 'reason'),
            };

            return true;
        } catch (\App\Exceptions\TicketWorkflowException|\App\Exceptions\TicketClaimRejected|\Illuminate\Auth\Access\AuthorizationException) {
            return false;
        } finally {
            DB::rollBack();
        }
    }

    private function ticketIn(string $state, string $severity, User $engineer, bool $paused, User $supervisor): Ticket
    {
        $category = AssetCategory::create(['name' => 'ECG']);
        $asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'ECG 01',
            'serial_number' => 'ECG-ACT-1', 'lifecycle_state' => 'commissioned']);
        $ticket = Ticket::create([
            'asset_id' => $asset->id, 'reported_by' => $engineer->id, 'state' => $state, 'severity' => $severity,
            'assigned_to' => in_array($state, ['reported', 'triaged'], true) ? null : $engineer->id,
            'description' => 'Fault', 'occurred_at' => now(), 'recorded_at' => now(),
        ]);
        if ($state === 'repaired') {
            $ticket->repairCloseouts()->create([
                'repairer_id' => $engineer->id,
                'checklist' => array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), true),
                'submitted_at' => now(),
            ]);
        }
        if ($paused) {
            SlaPause::create(['ticket_id' => $ticket->id, 'reason_code' => 'parts_on_order', 'ticket_state' => $state,
                'paused_at' => now(), 'paused_by' => $supervisor->id, 'paused_by_role' => Role::SUPERVISOR]);
        }

        return $ticket;
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }
}
