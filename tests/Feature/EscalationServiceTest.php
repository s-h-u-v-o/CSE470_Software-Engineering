<?php

namespace Tests\Feature;

use App\Exceptions\TicketWorkflowException;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\EscalationService;
use App\Services\Gaps\SlaBreachWithoutEscalationRule;
use App\Services\SlaEngine;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * F19: escalation chain, plus the G4 rule that depends on it.
 *
 * Basis: critical response 30 min, resolution 240 min; chain supervisor -> administrator;
 * step 60 min. Tickets are reported at 08:00 on 2026-01-01 (UTC).
 */
class EscalationServiceTest extends TestCase
{
    use RefreshDatabase;

    private TicketService $tickets;
    private SlaEngine $sla;
    private EscalationService $escalations;
    private Asset $asset;
    private User $reporter;
    private User $engineer;
    private User $supervisor;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['escalation.chain' => ['supervisor', 'administrator'], 'escalation.step_minutes' => 60]);
        SlaPolicy::updateOrCreate(['severity' => 'critical'], ['response_minutes' => 30, 'resolution_minutes' => 240, 'pause_allowed' => true]);
        SlaPolicy::updateOrCreate(['severity' => 'minor'], ['response_minutes' => 120, 'resolution_minutes' => 1440, 'pause_allowed' => false]);

        $this->tickets = app(TicketService::class);
        $this->sla = app(SlaEngine::class);
        $this->escalations = app(EscalationService::class);
        $this->reporter = $this->user(Role::DEPARTMENT_USER);
        $this->engineer = $this->user(Role::ENGINEER);
        $this->supervisor = $this->user(Role::SUPERVISOR);
        $this->admin = $this->user(Role::ADMINISTRATOR);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'X-Ray 02',
            'serial_number' => 'XR-ESC-1', 'lifecycle_state' => 'commissioned']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- Sweep: level 1 ---------------------------------------------------

    public function test_no_escalation_before_breach_including_at_the_exact_target(): void
    {
        $this->report('critical');

        $this->assertSame([], $this->sweepAt('08:30'));
        $this->assertSame(0, TicketEscalation::count());
    }

    public function test_response_breach_escalates_to_supervisor_once(): void
    {
        $ticket = $this->report('critical');

        $created = $this->sweepAt('08:31');
        $this->sweepAt('08:32'); // repeat sweep adds nothing

        $this->assertCount(1, $created);
        $e = TicketEscalation::sole();
        $this->assertSame([$ticket->id, 'response', 1, 'supervisor', 31, 30],
            [$e->ticket_id, $e->clock, $e->level, $e->to_role, $e->elapsed_minutes, $e->target_minutes]);
        $this->assertSame('08:31', $e->escalated_at->format('H:i'));

        $audit = AuditEntry::where('event_type', 'ticket.escalated')->sole();
        $this->assertSame(['response', 1, 'supervisor'], [$audit->payload['clock'], $audit->payload['level'], $audit->payload['to_role']]);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_response_and_resolution_breaches_escalate_separately(): void
    {
        $this->report('critical');

        $this->sweepAt('12:01'); // response 241 > 30, resolution 241 > 240

        $this->assertEqualsCanonicalizing(['response', 'resolution'], TicketEscalation::pluck('clock')->all());
    }

    // --- Sweep: moving up the chain --------------------------------------

    public function test_unacknowledged_escalation_moves_to_next_authority_after_step(): void
    {
        $this->report('critical');
        $this->sweepAt('08:31');

        $this->assertSame([], $this->sweepAt('09:30'), '59 minutes later: still level 1');
        $created = $this->sweepAt('09:31');

        $this->assertCount(1, $created);
        $this->assertSame([2, 'administrator', 91], [$created[0]->level, $created[0]->to_role, $created[0]->elapsed_minutes]);
    }

    public function test_chain_stops_at_its_last_authority(): void
    {
        $this->report('critical');
        $this->sweepAt('08:31');
        $this->sweepAt('09:31');

        $this->sweepAt('11:00');

        $this->assertSame([1, 2], TicketEscalation::orderBy('level')->pluck('level')->all());
    }

    public function test_acknowledged_escalation_does_not_climb(): void
    {
        $this->report('critical');
        $this->sweepAt('08:31');
        $this->escalations->acknowledge(TicketEscalation::sole(), $this->supervisor, 'Calling vendor now');

        $this->assertSame([], $this->sweepAt('10:00'));
    }

    public function test_breach_on_a_stopped_clock_is_recorded_but_does_not_climb(): void
    {
        $ticket = $this->report('critical');
        $this->at('08:35');
        $this->tickets->triage($ticket, $this->engineer, 'critical');
        $this->at('08:40');
        $this->tickets->claim($ticket, $this->engineer); // response stopped at 40 min, breached

        $first = $this->sweepAt('08:45');
        $later = $this->sweepAt('11:00');

        $this->assertSame(['response', 1, 40], [$first[0]->clock, $first[0]->level, $first[0]->elapsed_minutes]);
        $this->assertSame([], $later);
    }

    public function test_paused_clock_does_not_breach_and_is_not_escalated(): void
    {
        $ticket = $this->report('critical');
        $this->at('08:05');
        $this->tickets->triage($ticket, $this->engineer, 'critical');
        $this->tickets->claim($ticket, $this->engineer);
        $this->at('08:10');
        $this->tickets->awaitParts($ticket, $this->engineer, 'Valve on order');
        $this->sla->pause($ticket, $this->supervisor, 'parts_on_order');

        $this->assertSame([], $this->sweepAt('20:00')); // resolution frozen at 10 minutes
    }

    public function test_closed_untriaged_and_unbreached_tickets_are_skipped(): void
    {
        $this->report(null);                                   // no severity, no policy
        $this->report('minor');                                // minor response target 120
        $closed = $this->report('critical');
        $closed->update(['state' => 'closed']);

        $this->assertSame([], $this->sweepAt('09:00'));
    }

    // --- Acknowledgement ----------------------------------------------------

    public function test_acknowledgement_requires_the_receiving_role_or_an_administrator(): void
    {
        $this->report('critical');
        $this->sweepAt('08:31');
        $e = TicketEscalation::sole();

        $this->assertThrows(fn () => $this->escalations->acknowledge($e, $this->engineer), TicketWorkflowException::class);
        $this->assertNull($e->fresh()->acknowledged_at);

        $this->at('08:40');
        $this->escalations->acknowledge($e, $this->admin, 'Taking over');
        $this->assertSame([$this->admin->id, 'Taking over', '08:40'],
            [$e->fresh()->acknowledged_by, $e->fresh()->acknowledgement_note, $e->fresh()->acknowledged_at->format('H:i')]);

        $this->assertThrows(fn () => $this->escalations->acknowledge($e, $this->supervisor), TicketWorkflowException::class);
        $this->assertSame(1, AuditEntry::where('event_type', 'ticket.escalation_acknowledged')->count());
    }

    public function test_level_two_cannot_be_acknowledged_by_a_supervisor(): void
    {
        $this->report('critical');
        $this->sweepAt('08:31');
        $this->sweepAt('09:31');
        $levelTwo = TicketEscalation::where('level', 2)->sole();

        $this->expectException(TicketWorkflowException::class);
        $this->escalations->acknowledge($levelTwo, $this->supervisor);
    }

    // --- G4 rule ------------------------------------------------------------

    public function test_g4_flags_each_breached_clock_without_an_escalation_and_names_records(): void
    {
        $ticket = $this->report('critical');

        $findings = app(SlaBreachWithoutEscalationRule::class)->evaluate($this->at('12:01'));

        $this->assertCount(2, $findings);
        $this->assertSame(['G4', 'G4'], array_map(fn ($f) => $f->code, $findings));
        $response = collect($findings)->firstWhere('detail', 'response');
        $this->assertSame([$ticket->id, 'response', 241, 30],
            [$response->records['ticket_id'], $response->records['clock'], $response->records['elapsed_minutes'], $response->records['target_minutes']]);
        $this->assertStringContainsString("Ticket #{$ticket->id}", $response->message);
        $this->assertNotSame($findings[0]->fingerprint(), $findings[1]->fingerprint());
    }

    public function test_g4_is_silent_once_the_breach_is_escalated(): void
    {
        $this->report('critical');
        $this->sweepAt('12:01');

        $this->assertSame([], app(SlaBreachWithoutEscalationRule::class)->evaluate($this->at('12:05')));
    }

    public function test_g4_is_silent_when_nothing_is_breached(): void
    {
        $this->report('critical');

        $this->assertSame([], app(SlaBreachWithoutEscalationRule::class)->evaluate($this->at('08:30')));
    }

    public function test_g4_flags_a_closed_ticket_whose_breach_was_never_escalated(): void
    {
        $ticket = $this->report('critical');
        $this->at('08:31');
        $this->tickets->triage($ticket, $this->engineer, 'critical');
        $this->tickets->claim($ticket, $this->engineer);
        $ticket->update(['state' => 'closed']);

        $findings = app(SlaBreachWithoutEscalationRule::class)->evaluate($this->at('09:00'));

        $this->assertSame(['response'], array_map(fn ($f) => $f->detail, $findings));
    }

    // --- Command ------------------------------------------------------------

    public function test_escalate_command_runs_the_sweep(): void
    {
        $this->report('critical');
        $this->at('08:31');

        $this->artisan('tickets:escalate')->expectsOutputToContain('1 escalation(s) recorded.')->assertExitCode(0);
        $this->assertSame(1, TicketEscalation::count());
    }

    // ------------------------------------------------------------------------

    private function report(?string $severity): Ticket
    {
        $this->at('08:00');

        return $this->tickets->report($this->asset, $this->reporter, 'Fault', $severity);
    }

    private function sweepAt(string $time): array
    {
        return $this->escalations->sweep($this->at($time));
    }

    private function at(string $time): Carbon
    {
        $now = Carbon::parse("2026-01-01 {$time}:00", 'UTC');
        Carbon::setTestNow($now);

        return $now;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
