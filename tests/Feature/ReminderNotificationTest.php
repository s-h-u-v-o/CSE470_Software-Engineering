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
