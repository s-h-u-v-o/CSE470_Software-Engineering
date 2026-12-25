<?php

namespace Tests\Concerns;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Real concurrency tests (brief Section 14): separate OS processes, each with its
 * own database connection, started at the same instant.
 *
 * Database used for the race (never the in-memory test database):
 *   default            a temporary SQLite file
 *   RACE_DB=mysql      a dedicated MySQL database (RACE_DB_DATABASE, default biomedops_race).
 *                      It is wiped with migrate:fresh, so its name must contain "race".
 *   RACE_DB_HOST / RACE_DB_PORT / RACE_DB_USERNAME / RACE_DB_PASSWORD as needed.
 *
 * Call setUpRaceDatabase() in setUp() and tearDownRaceDatabase() in tearDown().
 */
trait RunsProcessRaces
{
    private string $raceDefaultConnection;
    private ?string $raceSqliteFile = null;
    private array $raceChildEnv = [];

    protected function setUpRaceDatabase(): void
    {
        $this->raceDefaultConnection = config('database.default');

        if (env('RACE_DB') === 'mysql') {
            $database = env('RACE_DB_DATABASE', 'biomedops_race');
            if (!str_contains($database, 'race')) {
                $this->markTestSkipped('RACE_DB_DATABASE must contain "race"; it is wiped by this test.');
            }
            $connection = [
                'host' => env('RACE_DB_HOST', env('DB_HOST', '127.0.0.1')),
                'port' => env('RACE_DB_PORT', env('DB_PORT', '3306')),
                'database' => $database,
                'username' => env('RACE_DB_USERNAME', env('DB_USERNAME', 'biomedops_user')),
                'password' => env('RACE_DB_PASSWORD', env('DB_PASSWORD', 'password123')),
            ];
            config(['database.connections.race' => array_merge(config('database.connections.mysql'), $connection)]);
            $this->raceChildEnv = ['DB_CONNECTION' => 'mysql', 'DB_HOST' => $connection['host'], 'DB_PORT' => $connection['port'],
                'DB_DATABASE' => $database, 'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password']];
        } else {
            $this->raceSqliteFile = storage_path('framework/testing/race-' . getmypid() . '-' . uniqid() . '.sqlite');
            @mkdir(dirname($this->raceSqliteFile), 0777, true);
            touch($this->raceSqliteFile);
            config(['database.connections.race' => array_merge(config('database.connections.sqlite'), ['database' => $this->raceSqliteFile])]);
            $this->raceChildEnv = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->raceSqliteFile];
        }
        $this->raceChildEnv += ['DB_URL' => '', 'APP_ENV' => 'testing'];

        config(['database.default' => 'race']);
        DB::purge('race');
        Artisan::call('migrate:fresh', ['--database' => 'race', '--force' => true]);
    }

    protected function tearDownRaceDatabase(): void
    {
        DB::disconnect('race');
        config(['database.default' => $this->raceDefaultConnection]);
        if ($this->raceSqliteFile) {
            @unlink($this->raceSqliteFile);
        }
    }

    /**
     * Start every artisan command at the same moment and wait for all of them.
     *
     * @param  list<list<string>>  $commands  artisan arguments, without "php artisan"
     * @return Collection<int, array{exit: ?int, json: ?array, stderr: string}>
     */
    protected function race(array $commands): Collection
    {
        DB::disconnect('race'); // the parent holds no connection or lock during the race
        $startAt = sprintf('%.6F', microtime(true) + 3.0);

        $processes = collect($commands)->map(fn (array $args) => new Process(
            [PHP_BINARY, 'artisan', ...$args, "--start-at={$startAt}"],
            base_path(), $this->raceChildEnv, null, 120,
        ))->each->start();
        $processes->each->wait();

        return $processes->map(fn (Process $p) => [
            'exit' => $p->getExitCode(),
            'json' => json_decode(trim($p->getOutput()), true),
            'stderr' => trim($p->getErrorOutput()),
        ])->values();
    }
}
