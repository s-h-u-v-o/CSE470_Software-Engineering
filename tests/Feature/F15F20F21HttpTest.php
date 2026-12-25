<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\OperatorAuthorization;
use App\Models\PartsRequisition;
use App\Models\PmBooking;
use App\Models\RosterShift;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorServiceLog;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** F15, F20, F21 through HTTP: pages render, forms reach the services, rule rejections show as errors. */
class F15F20F21HttpTest extends TestCase
{
    use RefreshDatabase;

    private AssetCategory $category;
    private Asset $asset;
    private User $engineer;
    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 07:00:00');
        config(['availability.categories' => []]);
        $this->category = AssetCategory::create(['name' => 'Ultrasound']);
        $this->asset = Asset::create(['asset_category_id' => $this->category->id, 'name' => 'US 04',
            'serial_number' => 'US-HTTP-4', 'lifecycle_state' => 'commissioned']);
        $this->engineer = $this->user(Role::ENGINEER);
        $this->supervisor = $this->user(Role::SUPERVISOR);
        $this->actingAs($this->supervisor);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_pm_booking_page_books_and_shows_rejections(): void
    {
        $plan = app(PmService::class)->createPlan($this->asset, null, 'US 04 PM', 60, now()->subDays(50));
        OperatorAuthorization::create(['user_id' => $this->engineer->id, 'asset_category_id' => $this->category->id,
            'valid_from' => '2026-12-01', 'valid_to' => '2026-12-31']);
        RosterShift::create(['user_id' => $this->engineer->id, 'start_time' => '2026-12-15 08:00', 'end_time' => '2026-12-15 16:00']);

        $this->get(route('pm.bookings'))->assertOk()->assertSee('Book a PM slot')->assertSee('US 04 PM');

        $this->post(route('pm.bookings.store'), ['pm_plan_id' => $plan->id, 'engineer_id' => $this->engineer->id,
            'starts_at' => '2026-12-15T09:00'])->assertSessionHas('success');
        $this->post(route('pm.bookings.store'), ['pm_plan_id' => $plan->id, 'engineer_id' => $this->engineer->id,
            'starts_at' => '2026-12-15T11:00'])->assertSessionHas('error');

        $booking = PmBooking::sole();
        $this->actingAs($this->engineer);
        $this->post(route('pm.bookings.reschedule', $booking), ['starts_at' => '2026-12-15T13:00', 'reason' => 'Clinic running late',
            'acting_user_id' => $this->supervisor->id])->assertSessionHas('success');
        $this->get(route('pm.bookings'))->assertOk()->assertSee('moved from #' . $booking->id)->assertSee('Clinic running late');
    }

    public function test_parts_page_raises_and_receives_a_requisition(): void
    {
        $ticket = Ticket::create(['asset_id' => $this->asset->id, 'reported_by' => $this->supervisor->id,
            'assigned_to' => $this->engineer->id, 'state' => 'assigned', 'severity' => 'major',
            'description' => 'Probe cable', 'occurred_at' => now(), 'recorded_at' => now()]);
        $store = $this->user(Role::STORE_KEEPER);

        $this->actingAs($this->engineer);
        $this->get(route('parts.index'))->assertOk()->assertSee('Request a part');
        $this->post(route('parts.store'), ['ticket_id' => $ticket->id, 'part_name' => 'Probe cable', 'quantity' => 1,
            'reason' => 'Insulation cracked', 'acting_user_id' => $store->id])->assertSessionHas('success');
        $this->assertSame('awaiting_parts', $ticket->fresh()->state);

        $req = PartsRequisition::sole();
        $departmentUser = $this->user(Role::DEPARTMENT_USER);
        $this->actingAs($departmentUser);
        $this->post(route('parts.receive', $req), ['acting_user_id' => $store->id])->assertSessionHas('error');
        $this->actingAs($store);
        $this->post(route('parts.receive', $req), ['note' => 'Arrived'])->assertSessionHas('success');
        $this->assertSame('assigned', $ticket->fresh()->state);
        $this->get(route('parts.index'))->assertOk()->assertSee('Arrived');
    }

    public function test_vendor_page_logs_a_visit_and_shows_the_scorecard(): void
    {
        $this->actingAs($this->engineer);
        $this->get(route('vendors.index'))->assertOk()->assertSee('Scorecard');
        $this->post(route('vendors.store'), ['name' => 'SonoCare', 'acting_user_id' => $this->supervisor->id])->assertSessionHas('error');
        $this->actingAs($this->supervisor);
        $this->post(route('vendors.store'), ['name' => 'SonoCare', 'acting_user_id' => $this->engineer->id])->assertSessionHas('success');

        $vendor = Vendor::sole();
        $this->actingAs($this->engineer);
        $this->post(route('vendors.visits.store'), ['vendor_id' => $vendor->id, 'called_at' => '2026-12-14T05:00',
            'acting_user_id' => $this->supervisor->id])->assertSessionHas('success');
        $visit = VendorServiceLog::sole();
        $this->post(route('vendors.visits.arrival', $visit), ['arrived_at' => '2026-12-14T06:30'])
            ->assertSessionHas('success');
        $this->post(route('vendors.visits.outcome', $visit), ['outcome' => 'resolved', 'closed_at' => '2026-12-14T06:50',
            'acting_user_id' => $this->supervisor->id])->assertSessionHas('success');

        $this->get(route('vendors.index'))->assertOk()->assertSee('SonoCare')->assertSee('1h 30m')->assertSee('Insufficient data');
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
