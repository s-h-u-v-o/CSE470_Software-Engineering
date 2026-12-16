<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Services\AuditChainService;
use App\Support\Role;
use Tests\Concerns\RunsProcessRaces;
use Tests\TestCase;

/**
 * F17 acceptance: 20 independent OS processes, each with its own database
 * connection, claim one ticket at the same moment. Exactly one succeeds.
 * See Tests\Concerns\RunsProcessRaces for the database used (SQLite file or RACE_DB=mysql).
 */
class TicketClaimConcurrencyTest extends TestCase
{
    use RunsProcessRaces;

    private const PROCESSES = 20;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRaceDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownRaceDatabase();
        parent::tearDown();
    }

    public function test_twenty_concurrent_processes_claim_one_ticket_and_exactly_one_wins(): void
    {
        $reporter = User::factory()->create();
        $engineers = collect(range(1, self::PROCESSES))->map(function () {
            $user = User::factory()->create();
            $user->role = Role::ENGINEER;
            $user->save();

            return $user;
        });
        $category = AssetCategory::create(['name' => 'Autoclave']);
        $asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'Autoclave 01',
            'serial_number' => 'AC-RACE-1', 'lifecycle_state' => 'commissioned']);
        $ticket = Ticket::create(['asset_id' => $asset->id, 'reported_by' => $reporter->id, 'state' => 'triaged',
            'severity' => 'critical', 'description' => 'Door seal failure', 'occurred_at' => now(), 'recorded_at' => now()]);
        $results = $this->race($engineers->map(fn (User $engineer) =>
            ['tickets:claim', (string) $ticket->id, (string) $engineer->id])->all());
        $winners = $results->filter(fn ($r) => $r['exit'] === 0);
        $losers = $results->filter(fn ($r) => $r['exit'] === 1);

        $this->assertSame([], $results->pluck('stderr')->filter()->values()->all(), 'No process may crash');
        $this->assertCount(1, $winners, 'Exactly one claim succeeds');
        $this->assertCount(self::PROCESSES - 1, $losers, 'Every other claim is rejected');
        foreach ($losers as $loser) {
            $this->assertFalse($loser['json']['claimed']);
            $this->assertStringContainsString('already claimed', $loser['json']['reason']);
        }

        $winnerId = $winners->first()['json']['engineer_id'];
        $fresh = Ticket::find($ticket->id);
        $this->assertSame(['assigned', $winnerId], [$fresh->state, $fresh->assigned_to]);
        $this->assertSame(1, TicketEvent::where('ticket_id', $ticket->id)->where('event_type', 'claimed')->count());
        $this->assertSame(1, AuditEntry::where('event_type', 'ticket.claimed')->count());
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }
}
