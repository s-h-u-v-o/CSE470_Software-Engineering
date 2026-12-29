<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\InAppReminder;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Services\PmDeferralService;
use App\Services\PmService;
use App\Services\ReminderService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReminderNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sweep_accepts_a_carbon_interface_clock_override(): void
    {
        $this->assertSame(
            0,
            app(ReminderService::class)->sweep(Carbon::parse('2026-12-29 12:00:00'))
        );
    }

    public function test_pm_due_reminders_use_the_existing_window_and_are_deduplicated(): void
    {
        $engineer = $this->user(Role::ENGINEER);
        $supervisor = $this->user(Role::SUPERVISOR);
        $administrator = $this->user(Role::ADMINISTRATOR);
        $category = AssetCategory::create(['name' => 'ECG']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'ECG 07',
            'serial_number' => 'ECG-F27-07',
            'lifecycle_state' => 'commissioned',
        ]);
        $plan = app(PmService::class)->createPlan(
            $asset,
            null,
            'ECG preventive maintenance',
            30,
            now()->subDays(27),
        );

        $this->assertSame(2, app(ReminderService::class)->sweep());
        $this->assertSame(0, app(ReminderService::class)->sweep());
        $this->assertSame(1, InAppReminder::where('user_id', $engineer->id)->where('kind', 'pm_due_soon')->count());
        $this->assertSame(1, InAppReminder::where('user_id', $supervisor->id)->where('kind', 'pm_due_soon')->count());
        $this->assertSame(0, InAppReminder::where('user_id', $administrator->id)->count());

        Carbon::setTestNow($plan->next_due_at->copy()->addMinute());
        $this->assertSame(2, app(ReminderService::class)->sweep());
        $this->assertSame(2, InAppReminder::whereIn('user_id', [$engineer->id, $supervisor->id])->where('kind', 'pm_overdue')->count());
        $this->assertSame(2, InAppReminder::whereIn('user_id', [$engineer->id, $supervisor->id])->where('kind', 'pm_due_soon')->count());
    }

    public function test_approved_pm_deferral_moves_the_reminder_deadline(): void
    {
        $engineer = $this->user(Role::ENGINEER);
        $supervisor = $this->user(Role::SUPERVISOR);
        $category = AssetCategory::create(['name' => 'Autoclave']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Autoclave 03',
            'serial_number' => 'AUTO-F27-03',
            'lifecycle_state' => 'commissioned',
        ]);
        $plan = app(PmService::class)->createPlan(
            $asset,
            null,
            'Autoclave preventive maintenance',
            30,
            now()->subDays(40),
        );
        $deferral = app(PmDeferralService::class)->request(
            $plan,
            $engineer,
            now()->addDays(10),
            'Spare components are scheduled to arrive.',
        );
        app(PmDeferralService::class)->approve($deferral, $supervisor);

        $this->assertSame(0, app(ReminderService::class)->sweep());
        $this->assertSame(0, InAppReminder::count());

        Carbon::setTestNow(now()->addDays(11));
        $this->assertSame(2, app(ReminderService::class)->sweep());
        $overdue = InAppReminder::where('kind', 'pm_overdue')->get();
        $this->assertCount(2, $overdue);
        $this->assertStringContainsString('Jan 08, 2027', $overdue->first()->message);
    }

    public function test_sla_breach_reminder_targets_assignee_and_escalation_role_once(): void
    {
        $reporter = $this->user(Role::DEPARTMENT_USER);
        $engineer = $this->user(Role::ENGINEER);
        $supervisor = $this->user(Role::SUPERVISOR);
        $other = $this->user(Role::ADMINISTRATOR);
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'XR-F27-01',
            'lifecycle_state' => 'commissioned',
        ]);
        SlaPolicy::updateOrCreate(['severity' => 'critical'], [
            'response_minutes' => 30,
            'resolution_minutes' => 30,
            'pause_allowed' => true,
        ]);
        $ticket = Ticket::create([
            'asset_id' => $asset->id,
            'reported_by' => $reporter->id,
            'assigned_to' => $engineer->id,
            'state' => 'assigned',
            'severity' => 'critical',
            'description' => 'Image quality fault',
            'occurred_at' => now()->subHour(),
            'recorded_at' => now()->subHour(),
        ]);
        TicketEvent::create([
            'ticket_id' => $ticket->id,
            'event_type' => 'state_changed',
            'from_state' => 'triaged',
            'to_state' => 'assigned',
            'actor_id' => $engineer->id,
            'actor_role' => Role::ENGINEER,
            'occurred_at' => now()->subMinutes(55),
            'recorded_at' => now()->subMinutes(55),
        ]);

        $this->assertSame(2, app(ReminderService::class)->sweep());
        $this->assertSame(0, app(ReminderService::class)->sweep());
        $this->assertSame(1, InAppReminder::where('user_id', $engineer->id)->where('kind', 'sla_breach')->count());
        $this->assertSame(1, InAppReminder::where('user_id', $supervisor->id)->where('kind', 'sla_breach')->count());
        $this->assertSame(0, InAppReminder::where('user_id', $other->id)->count());
    }

    public function test_inbox_only_shows_and_marks_the_signed_in_users_reminders(): void
    {
        $owner = $this->user(Role::ENGINEER);
        $other = $this->user(Role::SUPERVISOR);
        $ownedReminder = $this->reminder($owner, 'Owner reminder');
        $otherReminder = $this->reminder($other, 'Private reminder');

        $this->actingAs($owner)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Owner reminder')
            ->assertDontSee('Private reminder');

        $this->post(route('notifications.read', $ownedReminder))->assertRedirect();
        $this->assertNotNull($ownedReminder->fresh()->read_at);

        $this->post(route('notifications.read', $otherReminder))->assertNotFound();
        $this->assertNull($otherReminder->fresh()->read_at);
    }

    public function test_role_notifications_filter_and_mark_all_read_work(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $supervisor = $this->user(Role::SUPERVISOR);
        $engineer = $this->user(Role::ENGINEER);
        $storeKeeper = $this->user(Role::STORE_KEEPER);
        $auditor = $this->user(Role::AUDITOR);
        $operator = $this->user(Role::DEPARTMENT_USER);

        $category = AssetCategory::create(['name' => 'X-Ray']);
        $crated = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray Crated',
            'serial_number' => 'XR-CRATED-1',
            'lifecycle_state' => 'received_crated',
        ]);
        \App\Models\WarrantyTerm::create([
            'asset_id' => $crated->id,
            'provider_name' => 'GE',
            'term_type' => 'warranty',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);
        $commissioned = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray Active',
            'serial_number' => 'XR-ACTIVE-1',
            'lifecycle_state' => 'commissioned',
        ]);
        Ticket::create([
            'asset_id' => $commissioned->id,
            'reported_by' => $operator->id,
            'state' => 'reported',
            'severity' => 'critical',
            'description' => 'Display down',
            'occurred_at' => now()->subHour(),
            'recorded_at' => now()->subHour(),
        ]);
        $plan = app(PmService::class)->createPlan($commissioned, null, 'X-Ray PM', 30, now()->subDays(40));
        app(PmDeferralService::class)->request($plan, $engineer, now()->addDays(10), 'Waiting for vendor service slot.');

        $this->actingAs($admin)
            ->post(route('notifications.generate'))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHas('success');

        $this->assertGreaterThan(0, InAppReminder::where('user_id', $admin->id)->count());
        $this->assertGreaterThan(0, InAppReminder::where('user_id', $supervisor->id)->count());
        $this->assertGreaterThan(0, InAppReminder::where('user_id', $engineer->id)->count());
        $this->assertGreaterThan(0, InAppReminder::where('user_id', $storeKeeper->id)->count());
        $this->assertGreaterThan(0, InAppReminder::where('user_id', $operator->id)->count());

        // Deduplicated on repeat run
        $this->actingAs($auditor)->post(route('notifications.generate'));
        $before = InAppReminder::count();
        $this->actingAs($admin)->post(route('notifications.generate'));
        $this->assertSame($before, InAppReminder::count());

        // Relative URLs work regardless of APP_URL
        $first = InAppReminder::where('user_id', $operator->id)->firstOrFail();
        $this->assertStringStartsWith('/', $first->url);

        // Unread filter + mark all read only affects the current user
        $otherUnreadBefore = InAppReminder::where('user_id', $supervisor->id)->whereNull('read_at')->count();
        $this->actingAs($admin)
            ->get(route('notifications.index', ['status' => 'unread']))
            ->assertOk()
            ->assertSee('Mark all read');

        $this->actingAs($admin)->post(route('notifications.read-all'))->assertRedirect();
        $this->assertSame(0, InAppReminder::where('user_id', $admin->id)->whereNull('read_at')->count());
        $this->assertSame($otherUnreadBefore, InAppReminder::where('user_id', $supervisor->id)->whereNull('read_at')->count());
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function reminder(User $user, string $title): InAppReminder
    {
        return InAppReminder::create([
            'user_id' => $user->id,
            'kind' => 'pm_due_soon',
            'source_type' => 'pm_plan',
            'source_id' => 1,
            'dedupe_key' => hash('sha256', $user->id.'|'.$title),
            'title' => $title,
            'message' => 'Reminder message.',
            'url' => route('pm.plans'),
        ]);
    }
}
