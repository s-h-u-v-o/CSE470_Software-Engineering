<?php

namespace Tests\Feature;

use App\Exceptions\TicketClaimRejected;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F17: transactional ticket claim, single-process rules. The race itself is in TicketClaimConcurrencyTest. */
class TicketClaimTest extends TestCase
{
    use RefreshDatabase;

    private TicketService $tickets;
    private Asset $asset;
    private User $reporter;
    private User $engineer;
    private User $otherEngineer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tickets = app(TicketService::class);
        $this->reporter = $this->user(Role::DEPARTMENT_USER);
        $this->engineer = $this->user(Role::ENGINEER);
        $this->otherEngineer = $this->user(Role::ENGINEER);
        $category = AssetCategory::create(['name' => 'Ventilator']);
        $this->asset = Asset::create([
            'asset_category_id' => $category->id, 'name' => 'Vent 01',
            'serial_number' => 'VENT-CLAIM-1', 'lifecycle_state' => 'commissioned',
        ]);
    }

    public function test_engineer_claims_a_triaged_ticket_with_event_and_audit_entry(): void
    {
        $ticket = $this->triaged();

        $this->tickets->claim($ticket, $this->engineer);

        $fresh = $ticket->fresh();
        $this->assertSame(['assigned', $this->engineer->id], [$fresh->state, $fresh->assigned_to]);
        $event = TicketEvent::where('ticket_id', $ticket->id)->where('event_type', 'claimed')->sole();
        $this->assertSame(['triaged', 'assigned', $this->engineer->id], [$event->from_state, $event->to_state, $event->actor_id]);

        $audit = AuditEntry::where('event_type', 'ticket.claimed')->sole();
        $this->assertSame($ticket->id, $audit->payload['ticket_id']);
        $this->assertSame($this->engineer->id, $audit->actor_id);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_second_claim_is_rejected_clearly_and_changes_nothing(): void
    {
        $ticket = $this->triaged();
        $this->tickets->claim($ticket, $this->engineer);

        try {
            $this->tickets->claim(Ticket::find($ticket->id), $this->otherEngineer);
            $this->fail('Second claim should be rejected');
        } catch (TicketClaimRejected $e) {
            $this->assertSame("Ticket #{$ticket->id} was already claimed by user #{$this->engineer->id}.", $e->getMessage());
        }

        $this->assertSame($this->engineer->id, $ticket->fresh()->assigned_to);
        $this->assertSame(1, TicketEvent::where('event_type', 'claimed')->count());
        $this->assertSame(1, AuditEntry::where('event_type', 'ticket.claimed')->count());
    }

    public function test_claiming_your_own_ticket_again_says_so(): void
    {
        $ticket = $this->triaged();
        $this->tickets->claim($ticket, $this->engineer);

        $this->expectException(TicketClaimRejected::class);
        $this->expectExceptionMessage('You have already claimed');
        $this->tickets->claim($ticket, $this->engineer);
    }

    public function test_only_triaged_tickets_can_be_claimed(): void
    {
        // Unassigned but not triaged -> "is 'reported'"; later states already have an engineer.
        $expected = ['reported' => "is 'reported'", 'awaiting_parts' => 'already claimed',
            'repaired' => 'already claimed', 'verified' => 'already claimed', 'closed' => 'already claimed'];
        foreach ($expected as $state => $message) {
            $ticket = $this->ticket($state);
            try {
                $this->tickets->claim($ticket, $this->engineer);
                $this->fail("Claim from {$state} should be rejected");
            } catch (TicketClaimRejected $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertSame($state, $ticket->fresh()->state);
            }
        }
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_only_engineers_can_claim(): void
    {
        $ticket = $this->triaged();
        foreach ([Role::SUPERVISOR, Role::DEPARTMENT_USER, Role::AUDITOR] as $role) {
            $this->assertThrows(fn () => $this->tickets->claim($ticket, $this->user($role)), AuthorizationException::class);
        }
        $this->assertNull($ticket->fresh()->assigned_to);
    }

    public function test_claim_command_reports_success_and_rejection_with_exit_codes(): void
    {
        $ticket = $this->triaged();

        $this->artisan('tickets:claim', ['ticket' => $ticket->id, 'engineer' => $this->engineer->id])
            ->expectsOutputToContain('"claimed":true')->assertExitCode(0);
        $this->artisan('tickets:claim', ['ticket' => $ticket->id, 'engineer' => $this->otherEngineer->id])
            ->expectsOutputToContain('already claimed')->assertExitCode(1);
    }

    private function triaged(): Ticket
    {
        return $this->ticket('triaged');
    }

    private function ticket(string $state): Ticket
    {
        return Ticket::create([
            'asset_id' => $this->asset->id, 'reported_by' => $this->reporter->id,
            'assigned_to' => in_array($state, ['reported', 'triaged'], true) ? null : $this->otherEngineer->id,
            'state' => $state, 'severity' => $state === 'reported' ? null : 'major',
            'description' => "Fixture {$state}", 'occurred_at' => now(), 'recorded_at' => now(),
        ]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
