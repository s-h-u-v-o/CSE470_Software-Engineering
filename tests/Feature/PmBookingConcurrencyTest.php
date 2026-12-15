<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\OperatorAuthorization;
use App\Models\PmBooking;
use App\Models\PmPlan;
use App\Models\RosterShift;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Support\Collection;
use Tests\Concerns\RunsProcessRaces;
use Tests\TestCase;

/**
 * F15 acceptance: concurrent bookings of one slot or one engineer yield exactly
 * one success. Separate OS processes, each with its own DB connection.
 * See Tests\Concerns\RunsProcessRaces for SQLite / RACE_DB=mysql.
 */
class PmBookingConcurrencyTest extends TestCase
{
    use RunsProcessRaces;

    private const PROCESSES = 20;

    private AssetCategory $category;
    private string $slot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRaceDatabase();
        config(['availability.categories' => []]);
        $this->category = AssetCategory::create(['name' => 'Autoclave']);
        // Real clock: child processes cannot share a frozen test time.
        $this->slot = now()->addDay()->setTime(10, 0)->format('Y-m-d H:i');
    }

    protected function tearDown(): void
    {
        $this->tearDownRaceDatabase();
        parent::tearDown();
    }

    public function test_twenty_engineers_racing_for_one_plan_slot_yield_one_booking(): void
    {
        $plan = $this->plans(1)->first();
        $engineers = $this->engineers(self::PROCESSES);

        $results = $this->race($engineers->map(fn (User $e) => ['pm:book', (string) $plan->id, (string) $e->id, $this->slot])->all());

        $this->assertExactlyOneWinner($results, 'already has an open booking');
        $this->assertSame(1, PmBooking::where('pm_plan_id', $plan->id)->booked()->count());
    }

    public function test_one_engineer_booked_for_twenty_overlapping_slots_at_once_yields_one_booking(): void
    {
        $plans = $this->plans(self::PROCESSES);
        $engineer = $this->engineers(1)->first();

        // Each plan's slot starts a minute later, so every pair overlaps.
        $base = \Illuminate\Support\Carbon::parse($this->slot);
        $results = $this->race($plans->values()->map(fn (PmPlan $p, int $i) =>
            ['pm:book', (string) $p->id, (string) $engineer->id, $base->copy()->addMinutes($i)->format('Y-m-d H:i')])->all());

        $this->assertExactlyOneWinner($results, 'is already booked');
        $this->assertSame(1, PmBooking::where('engineer_id', $engineer->id)->booked()->count());
    }

    private function assertExactlyOneWinner(Collection $results, string $loserReason): void
    {
        $winners = $results->filter(fn ($r) => $r['exit'] === 0);
        $losers = $results->filter(fn ($r) => $r['exit'] === 1);

        $this->assertSame([], $results->pluck('stderr')->filter()->values()->all(), 'No process may crash');
        $this->assertCount(1, $winners, 'Exactly one booking succeeds');
        $this->assertCount(self::PROCESSES - 1, $losers, 'Every other booking is rejected');
        foreach ($losers as $loser) {
            $this->assertFalse($loser['json']['booked']);
            $this->assertStringContainsString($loserReason, $loser['json']['reason']);
        }
        $this->assertSame(1, AuditEntry::where('event_type', 'pm.booked')->count());
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    /** @return Collection<int, PmPlan> */
    private function plans(int $count): Collection
    {
        return collect(range(1, $count))->map(function (int $i) {
            $asset = Asset::create(['asset_category_id' => $this->category->id, 'name' => "Autoclave {$i}",
                'serial_number' => "AC-BOOK-{$i}", 'lifecycle_state' => 'commissioned']);

            return app(PmService::class)->createPlan($asset, null, "Autoclave {$i} PM", 30, now()->subDays(20));
        });
    }

    /** @return Collection<int, User> */
    private function engineers(int $count): Collection
    {
        $day = \Illuminate\Support\Carbon::parse($this->slot);

        return collect(range(1, $count))->map(function () use ($day) {
            $user = User::factory()->create();
            $user->role = Role::ENGINEER;
            $user->save();
            OperatorAuthorization::create(['user_id' => $user->id, 'asset_category_id' => $this->category->id,
                'valid_from' => now()->subMonth(), 'valid_to' => now()->addMonth()]);
            RosterShift::create(['user_id' => $user->id, 'start_time' => $day->copy()->setTime(8, 0), 'end_time' => $day->copy()->setTime(17, 0)]);

            return $user;
        });
    }
}
