<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\StatusEvent;
use App\Models\Ticket;
use App\Models\TicketRepairCloseout;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\DowntimeLedger;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F16 -> F10: a ticket that blocks the machine is recorded as unplanned downtime, for exactly as long as it blocks. */
class TicketDowntimeTest extends TestCase
{
    use RefreshDatabase;

    private TicketService $tickets;
    private Asset $asset;
    private User $engineer;
    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->tickets = app(TicketService::class);
        $this->engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $this->supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'XR', 'serial_number' => 'XR-DT', 'lifecycle_state' => 'commissioned']);
        StatusEvent::create(['asset_id' => $this->asset->id, 'next_state' => 'commissioned', 'occurred_at' => now()->subDay(),
            'recorded_at' => now()->subDay(), 'actor_id' => $this->engineer->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_critical_ticket_is_downtime_from_report_until_verified(): void
    {
        $ticket = $this->report('critical');
        $this->at('09:00');
        $this->tickets->triage($ticket, $this->engineer, 'critical');
        $this->tickets->claim($ticket, $this->engineer);
        $this->assertSame(60, $this->unplanned(), 'still running');
        $this->at('10:00');
        $this->tickets->markRepaired($ticket, $this->engineer, $this->closeoutChecklist());
        $this->tickets->verify($ticket, $this->supervisor, false, 'Still faulty');
        $this->at('10:30');
        $this->tickets->markRepaired($ticket, $this->engineer, $this->closeoutChecklist());
        $this->tickets->verify($ticket, $this->supervisor, true);
        $this->at('12:00');
        $this->tickets->close($ticket, $this->supervisor);

        $this->assertSame(150, $this->unplanned(), '08:00 to 10:30');
        $this->assertSame(['start', 'end'], StatusEvent::where('ticket_id', $ticket->id)->orderBy('id')->pluck('downtime_action')->all());
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_severity_changes_start_and_stop_downtime(): void
    {
        $ticket = $this->report('minor');
        $this->tickets->triage($ticket, $this->engineer, 'minor');
        $this->assertSame(0, StatusEvent::whereNotNull('ticket_id')->count(), 'minor never blocks');

        $this->at('09:00');
        $this->tickets->reclassify($ticket, $this->supervisor, 'critical', 'Worse than thought');
        $this->at('09:20');
        $this->tickets->reclassify($ticket, $this->supervisor, 'minor', 'Cable reseated');
        $this->at('11:00');
        $this->assertSame(20, $this->unplanned());
        $this->tickets->reclassify($ticket, $this->supervisor, 'critical', 'Back again');
        $this->at('11:10');
        $this->assertSame(30, $this->unplanned(), 'a second interval is added');
    }

    public function test_two_blocking_tickets_do_not_double_count_and_hand_ended_downtime_is_safe(): void
    {
        $first = $this->report('critical');
        $this->at('09:00');
        $this->report('critical');
        $this->at('10:00');
        $this->assertSame(120, $this->unplanned());

        $start = StatusEvent::where('ticket_id', $first->id)->sole();
        $this->actingAs($this->supervisor)->post(route('assets.downtime.end', [$this->asset, $start]))->assertSessionHas('success');
        $this->tickets->triage($first, $this->engineer, 'minor');
        $this->assertSame(120, $this->unplanned(), 'ledger still pairs every start with one end');
    }

    public function test_major_ticket_follows_the_facility_setting(): void
    {
        $this->report('major');
        $this->assertSame(0, StatusEvent::whereNotNull('ticket_id')->count());

        config(['readiness.major_blocks' => true]);
        $this->report('major');
        $this->assertSame(1, StatusEvent::whereNotNull('ticket_id')->count());
    }

    private function report(string $severity): Ticket
    {
        return $this->tickets->report($this->asset, $this->engineer, 'Fault', $severity);
    }

    private function closeoutChecklist(): array
    {
        return array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), true);
    }

    private function at(string $time): void
    {
        Carbon::setTestNow("2026-12-15 {$time}:00");
    }

    private function unplanned(): int
    {
        return app(DowntimeLedger::class)->forAsset($this->asset->fresh())['unplanned_minutes'];
    }
}
