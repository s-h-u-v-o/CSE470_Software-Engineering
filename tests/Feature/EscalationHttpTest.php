<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Ticket;
use App\Models\TicketEscalation;
use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F17/F19 over HTTP: pages render, and the service rules still apply. */
class EscalationHttpTest extends TestCase
{
    use RefreshDatabase;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-01-01 08:00:00');
        $category = AssetCategory::create(['name' => 'ECG']);
        $asset = Asset::create(['asset_category_id' => $category->id, 'name' => 'ECG 07',
            'serial_number' => 'ECG-ESC-7', 'lifecycle_state' => 'commissioned']);
        $reporter = $this->user(Role::DEPARTMENT_USER);
        $this->ticket = Ticket::create(['asset_id' => $asset->id, 'reported_by' => $reporter->id,
            'state' => 'triaged', 'severity' => 'critical', 'description' => 'Lead fault',
            'occurred_at' => now(), 'recorded_at' => now()]);
        $this->actingAs($reporter);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_page_lists_claimable_tickets_and_engineer_can_claim(): void
    {
        $engineer = $this->user(Role::ENGINEER);

        $this->actingAs($engineer);
        $this->get(route('escalations.index'))->assertOk()->assertSee('Claim queue')->assertSee('ECG 07');
        $this->post(route('tickets.claim', $this->ticket), ['acting_user_id' => $this->ticket->reported_by])->assertSessionHas('success');
        $this->actingAs($this->user(Role::ENGINEER));
        $this->post(route('tickets.claim', $this->ticket), ['acting_user_id' => $engineer->id])
            ->assertSessionHas('error');

        $this->assertSame($engineer->id, $this->ticket->fresh()->assigned_to);
    }

    public function test_sweep_needs_supervisor_and_escalation_can_be_acknowledged(): void
    {
        Carbon::setTestNow('2026-01-01 08:31:00');
        $supervisor = $this->user(Role::SUPERVISOR);

        $this->actingAs($this->user(Role::ENGINEER));
        $this->post(route('escalations.sweep'), ['acting_user_id' => $supervisor->id])->assertSessionHas('error');
        $this->assertSame(0, TicketEscalation::count());

        $this->actingAs($supervisor);
        $this->post(route('escalations.sweep'), ['acting_user_id' => $this->ticket->reported_by])->assertSessionHas('success');
        $escalation = TicketEscalation::sole();
        $this->get(route('escalations.index'))->assertOk()->assertSee('31 / 30 min');

        $this->post(route('escalations.acknowledge', $escalation), ['acting_user_id' => $this->ticket->reported_by, 'note' => 'On it'])
            ->assertSessionHas('success');
        $this->assertSame($supervisor->id, $escalation->fresh()->acknowledged_by);
    }

    public function test_each_role_sees_only_the_buttons_it_can_use(): void
    {
        $escalation = TicketEscalation::create(['ticket_id' => $this->ticket->id, 'clock' => 'response', 'level' => 2,
            'to_role' => Role::ADMINISTRATOR, 'elapsed_minutes' => 91, 'target_minutes' => 30, 'escalated_at' => now()]);
        $claim = route('tickets.claim', $this->ticket);
        $sweep = route('escalations.sweep');
        $acknowledge = route('escalations.acknowledge', $escalation);

        $this->pageAs(Role::ENGINEER)->assertSee($claim)->assertDontSee($sweep)->assertDontSee($acknowledge);
        $this->pageAs(Role::ADMINISTRATOR)->assertDontSee($claim)->assertSee($sweep)->assertSee($acknowledge);
        $this->pageAs(Role::SUPERVISOR)->assertDontSee($claim)->assertSee($sweep)->assertDontSee($acknowledge)
            ->assertSee('Waiting for administrator');
        $this->post($acknowledge)->assertSessionHas('error',
            "Escalation #{$escalation->id} can only be acknowledged by the administrator role.");

        $escalation->update(['to_role' => Role::SUPERVISOR]);
        $this->pageAs(Role::SUPERVISOR)->assertSee($acknowledge);
        $this->actingAs($this->user(Role::ENGINEER))->post($acknowledge)->assertSessionHas('error',
            "Escalation #{$escalation->id} can only be acknowledged by the supervisor or administrator role.");
    }

    private function pageAs(string $role)
    {
        return $this->actingAs($this->user($role))->get(route('escalations.index'))->assertOk();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
