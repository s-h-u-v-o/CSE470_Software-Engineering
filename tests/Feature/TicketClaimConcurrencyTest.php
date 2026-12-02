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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * F17 acceptance: 20 independent OS processes, each with its own database
 * connection, claim one ticket at the same moment. Exactly one succeeds.
 *
 * Database used for the race (never the in-memory test database):
 *   default            a temporary SQLite file
 *   RACE_DB=mysql      a dedicated MySQL database (RACE_DB_DATABASE, default biomedops_race).
 *                      It is wiped with migrate:fresh, so its name must contain "race".
 *   RACE_DB_HOST / RACE_DB_PORT / RACE_DB_USERNAME / RACE_DB_PASSWORD as needed.
 */
class TicketClaimConcurrencyTest extends TestCase
{
    private const PROCESSES = 20;

    private string $previousDefault;
    private ?string $sqliteFile = null;
    private array $childEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDefault = config('database.default');

        if (env('RACE_DB') === 'mysql') {
            $database = env('RACE_DB_DATABASE', 'biomedops_race');
            if (!str_contains($database, 'race')) {
                $this->markTestSkipped('RACE_DB_DATABASE must contain "race"; it is wiped by this test.');
            }
            $connection = [
                'host' => env('RACE_DB_HOST', '127.0.0.1'), 'port' => env('RACE_DB_PORT', '3306'),
                'database' => $database, 'username' => env('RACE_DB_USERNAME', 'biomedops_user'),
                'password' => env('RACE_DB_PASSWORD', 'password123'),
            ];
            config(['database.connections.race' => array_merge(config('database.connections.mysql'), $connection)]);
            $this->childEnv = ['DB_CONNECTION' => 'mysql', 'DB_HOST' => $connection['host'], 'DB_PORT' => $connection['port'],
                'DB_DATABASE' => $database, 'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password']];
        } else {
            $this->sqliteFile = storage_path('framework/testing/claim-race-' . getmypid() . '.sqlite');
            @mkdir(dirname($this->sqliteFile), 0777, true);
            touch($this->sqliteFile);
            config(['database.connections.race' => array_merge(config('database.connections.sqlite'), ['database' => $this->sqliteFile])]);
            $this->childEnv = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->sqliteFile];
        }
        $this->childEnv += ['DB_URL' => '', 'APP_ENV' => 'testing'];

        config(['database.default' => 'race']);
        DB::purge('race');
        Artisan::call('migrate:fresh', ['--database' => 'race', '--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('race');
        config(['database.default' => $this->previousDefault]);
        if ($this->sqliteFile) {
            @unlink($this->sqliteFile);
        }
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
        DB::disconnect('race'); // the parent holds no connection or lock during the race

        $startAt = sprintf('%.6F', microtime(true) + 3.0);
        $processes = $engineers->map(fn (User $engineer) => new Process(
            [PHP_BINARY, 'artisan', 'tickets:claim', (string) $ticket->id, (string) $engineer->id, "--start-at={$startAt}"],
            base_path(), $this->childEnv, null, 120,
        ))->each->start();
        $processes->each->wait();

        $results = $processes->map(fn (Process $p) => [
            'exit' => $p->getExitCode(),
            'json' => json_decode(trim($p->getOutput()), true),
            'stderr' => trim($p->getErrorOutput()),
        ]);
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
