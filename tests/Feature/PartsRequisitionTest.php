<?php

namespace Tests\Feature;

use App\Exceptions\TicketWorkflowException;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\PartsRequisition;
use App\Models\SlaPause;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\PartsRequisitionService;
use App\Services\SlaEngine;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F20: spare-parts requisition linked to a ticket. */
class PartsRequisitionTest extends TestCase
{
    use RefreshDatabase;

    private TicketService $tickets;
    private PartsRequisitionService $parts;
    private Asset $asset;
    private User $reporter;
    private User $engineer;
    private User $otherEngineer;
    private User $supervisor;
    private User $storeKeeper;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->tickets = app(TicketService::class);
        $this->parts = app(PartsRequisitionService::class);
        $this->reporter = $this->user(Role::DEPARTMENT_USER);
        $this->engineer = $this->user(Role::ENGINEER);
        $this->otherEngineer = $this->user(Role::ENGINEER);
        $this->supervisor = $this->user(Role::SUPERVISOR);
        $this->storeKeeper = $this->user(Role::STORE_KEEPER);
        $category = AssetCategory::create(['name' => 'Ventilator']);
        $this->asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'Vent 03',
            'serial_number' => 'VENT-PARTS-3', 'lifecycle_state' => 'commissioned']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_requisition_links_to_ticket_and_moves_it_to_awaiting_parts(): void
    {
        $ticket = $this->assignedTicket();

        $req = $this->parts->request($ticket, $this->engineer, 'Flow sensor', 2, 'Sensor reads zero', 'FS-200');

        $this->assertSame([$ticket->id, 'requested', 2, 'FS-200'], [$req->ticket_id, $req->status, $req->quantity, $req->part_number]);
        $this->assertSame('awaiting_parts', $ticket->fresh()->state);
        $event = $ticket->events()->where('event_type', 'awaiting_parts')->sole();
        $this->assertSame("Parts requisition #{$req->id}: 2 x Flow sensor", $event->reason);
        $this->assertSame(1, AuditEntry::where('event_type', 'parts.requested')->count());
    }

    public function test_receipt_resumes_work_and_ends_an_sla_pause(): void
    {
        SlaPolicy::updateOrCreate(['severity' => 'critical'], ['response_minutes' => 30, 'resolution_minutes' => 240, 'pause_allowed' => true]);
        $ticket = $this->assignedTicket();
        $req = $this->parts->request($ticket, $this->engineer, 'Flow sensor', 1, 'Sensor reads zero');
        app(SlaEngine::class)->pause($ticket, $this->supervisor, 'parts_on_order');

        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->parts->receive($req, $this->storeKeeper, 'Delivered by courier');

        $this->assertSame(['received', $this->storeKeeper->id, 'Delivered by courier'],
            [$req->fresh()->status, $req->fresh()->closed_by, $req->fresh()->close_note]);
        $this->assertSame('assigned', $ticket->fresh()->state);
        $resumed = $ticket->events()->where('event_type', 'parts_received')->sole();
        $this->assertSame([Role::STORE_KEEPER, 'awaiting_parts', 'assigned'], [$resumed->actor_role, $resumed->from_state, $resumed->to_state]);
        $this->assertSame('10:00', SlaPause::sole()->resumed_at->format('H:i'));
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_work_resumes_only_when_every_open_requisition_is_closed(): void
    {
        $ticket = $this->assignedTicket();
        $sensor = $this->parts->request($ticket, $this->engineer, 'Flow sensor', 1, 'Reads zero');
        $valve = $this->parts->request($ticket, $this->engineer, 'Exhalation valve', 1, 'Leaking');

        $this->parts->receive($sensor, $this->storeKeeper);
        $this->assertSame('awaiting_parts', $ticket->fresh()->state, 'valve still open');

        $this->parts->cancel($valve, $this->engineer, 'Valve cleaned, no replacement needed');
        $this->assertSame('assigned', $ticket->fresh()->state);
        $this->assertSame(['received', 'cancelled'], PartsRequisition::orderBy('id')->pluck('status')->all());
    }

    public function test_manual_resume_is_blocked_while_a_requisition_is_open(): void
    {
        $ticket = $this->assignedTicket();
        $req = $this->parts->request($ticket, $this->engineer, 'Flow sensor', 1, 'Reads zero');

        try {
            $this->tickets->resumeWork($ticket, $this->engineer, 'Trying to skip');
            $this->fail('Resume should be blocked');
        } catch (TicketWorkflowException $e) {
            $this->assertStringContainsString("still waits for parts requisition #{$req->id}", $e->getMessage());
        }
        $this->assertSame('awaiting_parts', $ticket->fresh()->state);
    }

    public function test_requests_only_on_assigned_or_waiting_tickets_with_valid_input(): void
    {
        $assigned = $this->assignedTicket();
        foreach (['reported', 'triaged', 'awaiting_vendor', 'repaired', 'verified', 'closed'] as $state) {
            $t = $this->ticketIn($state);
            $this->assertRejected(fn () => $this->parts->request($t, $this->supervisor, 'Fuse', 1, 'Blown'), "is '{$state}'");
        }
        $this->assertRejected(fn () => $this->parts->request($assigned, $this->engineer, ' ', 1, 'x'), 'part name is required');
        $this->assertRejected(fn () => $this->parts->request($assigned, $this->engineer, 'Fuse', 0, 'x'), 'at least 1');
        $this->assertRejected(fn () => $this->parts->request($assigned, $this->engineer, 'Fuse', 1, ''), 'reason is required');
        $this->assertSame(0, PartsRequisition::count());
    }

    public function test_role_rules(): void
    {
        $ticket = $this->assignedTicket();

        $this->assertThrows(fn () => $this->parts->request($ticket, $this->storeKeeper, 'Fuse', 1, 'x'), AuthorizationException::class);
        $this->assertRejected(fn () => $this->parts->request($ticket, $this->otherEngineer, 'Fuse', 1, 'x'), 'Only the assigned engineer');

        $req = $this->parts->request($ticket, $this->supervisor, 'Fuse', 1, 'Blown');
        $this->assertThrows(fn () => $this->parts->receive($req, $this->reporter), AuthorizationException::class);
        $this->assertThrows(fn () => $this->parts->cancel($req, $this->storeKeeper, 'no'), AuthorizationException::class);
        $this->assertRejected(fn () => $this->parts->cancel($req, $this->otherEngineer, 'no'), 'Only the assigned engineer');
        $this->assertSame('requested', $req->fresh()->status);
    }

    public function test_closed_requisition_cannot_be_closed_again(): void
    {
        $req = $this->parts->request($this->assignedTicket(), $this->engineer, 'Fuse', 1, 'Blown');
        $this->parts->receive($req, $this->storeKeeper);

        $this->assertRejected(fn () => $this->parts->receive($req, $this->storeKeeper), 'already received');
        $this->assertRejected(fn () => $this->parts->cancel($req, $this->engineer, 'late'), 'already received');
    }

    public function test_receipt_on_a_ticket_that_is_no_longer_waiting_only_closes_the_requisition(): void
    {
        $ticket = $this->assignedTicket();
        $req = $this->parts->request($ticket, $this->engineer, 'Fuse', 1, 'Blown');
        $ticket->update(['state' => 'repaired']); // fixture: state changed outside this workflow

        $this->parts->receive($req, $this->storeKeeper);

        $this->assertSame('repaired', $ticket->fresh()->state);
        $this->assertFalse(AuditEntry::where('event_type', 'parts.received')->sole()->payload['ticket_resumed']);
    }

    // ------------------------------------------------------------------------

    private function assignedTicket(): Ticket
    {
        $ticket = $this->tickets->report($this->asset, $this->reporter, 'Low flow alarm', 'critical');
        $this->tickets->triage($ticket, $this->engineer, 'critical');
        $this->tickets->claim($ticket, $this->engineer);

        return $ticket;
    }

    private function ticketIn(string $state): Ticket
    {
        return Ticket::create(['asset_id' => $this->asset->id, 'reported_by' => $this->reporter->id,
            'assigned_to' => in_array($state, ['reported', 'triaged'], true) ? null : $this->engineer->id,
            'state' => $state, 'severity' => $state === 'reported' ? null : 'major',
            'description' => "Fixture {$state}", 'occurred_at' => now(), 'recorded_at' => now()]);
    }

    private function assertRejected(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail("Expected rejection containing: {$message}");
        } catch (TicketWorkflowException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
