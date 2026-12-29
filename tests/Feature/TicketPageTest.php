<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Ticket;
use App\Models\TicketRepairCloseout;
use App\Models\User;
use App\Services\TicketService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F16/F18 on the ticket page: the whole workflow can be done there, and each role sees only its own steps. */
class TicketPageTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;
    private User $reporter;
    private User $engineer;
    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $category = AssetCategory::create(['name' => 'ECG']);
        $this->asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'ECG 01',
            'serial_number' => 'ECG-PAGE-1', 'lifecycle_state' => 'commissioned']);
        $this->reporter = User::factory()->create(['role' => Role::DEPARTMENT_USER]);
        $this->engineer = User::factory()->create(['role' => Role::ENGINEER]);
        $this->supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
    }

    public function test_a_ticket_can_be_taken_from_triage_to_closed_on_its_page(): void
    {
        $ticket = $this->reported();

        $this->page($this->engineer, $ticket)->assertSee('Triage ticket');
        $this->post(route('tickets.triage', $ticket), ['severity' => 'critical'])->assertSessionHas('success');
        $this->page($this->supervisor, $ticket)->assertSee('Assign engineer');
        $this->post(route('tickets.assign', $ticket), ['engineer_id' => $this->engineer->id])->assertSessionHas('success');

        $this->page($this->engineer, $ticket)->assertSee('Mark repaired')->assertSee('Wait for vendor');
        $this->page($this->engineer, $ticket)->assertSee('Repair closeout checklist')
            ->assertSee('Applicable safety checks passed');
        $this->step($ticket, 'await_vendor', 'Vendor visit booked');
        $this->page($this->supervisor, $ticket)->assertSee('Pause SLA clock');
        $this->post(route('tickets.sla.pause', $ticket), ['reason_code' => 'vendor_visit_pending'])->assertSessionHas('success');
        $this->page($this->supervisor, $ticket)->assertSee('Resume SLA clock')
            ->assertSee('SLA paused')->assertDontSee('vendor_visit_pending');
        $this->post(route('tickets.sla.resume', $ticket))->assertSessionHas('success');

        $this->page($this->engineer, $ticket)->assertSee('Resume work');
        $this->step($ticket, 'resume_work');
        $this->step($ticket, 'repaired', 'Board replaced');
        $this->page($this->supervisor, $ticket)->assertSee('Verify: repair passed')
            ->assertSee('Repair closeout history')->assertSee($this->engineer->name);
        $this->step($ticket, 'verify_fail', 'Still noisy');
        $this->assertSame('assigned', $ticket->fresh()->state);
        $this->step($ticket, 'repaired');
        $this->step($ticket, 'verify_pass');
        $this->page($this->supervisor, $ticket)->assertSee('Close ticket');
        $this->step($ticket, 'close');

        $this->assertSame('closed', $ticket->fresh()->state);
        $this->page($this->supervisor, $ticket)->assertSee('is closed')->assertSee('Still noisy')->assertDontSee('Change severity');
    }

    public function test_each_role_sees_only_its_own_steps_and_the_server_refuses_the_rest(): void
    {
        $ticket = $this->reported();
        $this->page($this->reporter, $ticket)->assertDontSee('Triage ticket')->assertSee('Nothing for you to do now');

        app(TicketService::class)->triage($ticket, $this->engineer, 'major');
        $this->page($this->engineer, $ticket)->assertSee('Claim this ticket')->assertDontSee('Assign engineer');
        $this->post(route('tickets.claim', $ticket))->assertSessionHas('success');

        $other = User::factory()->create(['role' => Role::ENGINEER]);
        $this->page($other, $ticket)->assertDontSee('Mark repaired');
        $this->post(route('tickets.transition', $ticket), [
            'action' => 'repaired',
            'checklist' => array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), '1'),
        ])->assertSessionHas('error');
        $this->actingAs($this->reporter)->post(route('tickets.transition', $ticket), ['action' => 'close'])->assertSessionHas('error');
        $this->actingAs($this->engineer)->post(route('tickets.sla.pause', $ticket), ['reason_code' => 'parts_on_order'])->assertSessionHas('error');
        $this->post(route('tickets.transition', $ticket), ['action' => 'await_vendor'])->assertSessionHas('error');
        $this->post(route('tickets.transition', $ticket), ['action' => 'delete'])->assertSessionHasErrors('action');
        $this->assertSame('assigned', $ticket->fresh()->state);
    }

    public function test_repair_closeout_checklist_is_required_by_the_http_workflow(): void
    {
        $ticket = $this->reported();
        app(TicketService::class)->triage($ticket, $this->engineer, 'major');
        app(TicketService::class)->claim($ticket, $this->engineer);

        $this->actingAs($this->engineer)
            ->post(route('tickets.transition', $ticket), ['action' => 'repaired'])
            ->assertSessionHasErrors('checklist.repair_completed');

        $this->assertSame('assigned', $ticket->fresh()->state);
    }

    public function test_real_sla_times_are_shown_on_the_ticket_and_in_the_list(): void
    {
        $ticket = $this->reported('critical');
        $this->travel(45)->minutes();

        $this->page($this->reporter, $ticket)
            ->assertSee('Response (reported → assigned)')->assertSeeInOrder(['45 min', 'of 30 min', 'breached'])->assertSee('of 8h 0m')
            ->assertDontSee('In Progress');
        $this->get(route('tickets.index'))->assertOk()->assertSee('45 / 480 min');
    }

    public function test_menu_links_to_bookings_parts_and_vendors(): void
    {
        $this->actingAs($this->engineer)->get(route('tickets.index'))
            ->assertSee(route('pm.bookings'))->assertSee(route('parts.index'))->assertSee(route('vendors.index'));
    }

    private function reported(?string $severity = null): Ticket
    {
        return app(TicketService::class)->report($this->asset, $this->reporter, 'Lead fault', $severity);
    }

    private function page(User $as, Ticket $ticket)
    {
        return $this->actingAs($as)->get(route('tickets.show', $ticket))->assertOk();
    }

    private function step(Ticket $ticket, string $action, ?string $reason = null): void
    {
        $data = ['action' => $action, 'reason' => $reason];
        if ($action === 'repaired') {
            $data['checklist'] = array_fill_keys(array_keys(TicketRepairCloseout::REQUIRED_CHECKS), '1');
        }
        $this->post(route('tickets.transition', $ticket), $data)->assertSessionHas('success');
    }
}
