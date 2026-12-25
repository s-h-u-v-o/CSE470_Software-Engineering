<?php

namespace App\Console\Commands\Concerns;

/**
 * For the race tests: every process is given the same --start-at time and
 * sleeps until it, so they all hit the database at the same moment.
 */
trait WaitsForStartSignal
{
    protected function waitForStartSignal(): void
    {
        $startAt = (float) $this->option('start-at');
        if (!$startAt) {
            return;
        }
        while (($wait = $startAt - microtime(true)) > 0) {
            usleep((int) min($wait * 1_000_000, 50_000));
        }
    }
}
