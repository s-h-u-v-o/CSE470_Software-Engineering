<?php

namespace App\Support;

use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Re-run a whole top-level transaction after a lock conflict (MySQL deadlock or
 * lock wait timeout, SQLite "database is locked"), with jittered backoff.
 * A fallback only (brief Section 14): correctness comes from row locks and re-checks.
 * Inside an outer transaction there is nothing safe to retry, so the error is rethrown.
 */
trait RetriesLockConflicts
{
    use DetectsConcurrencyErrors;

    protected function retryOnLockConflict(callable $work, int $attempts = 25): mixed
    {
        $outermost = DB::transactionLevel() === 0;
        for ($attempt = 1; ; $attempt++) {
            try {
                return $work();
            } catch (QueryException $e) {
                if (!$outermost || $attempt >= $attempts || !$this->causedByConcurrencyError($e)) {
                    throw $e;
                }
                usleep(random_int(5_000, 40_000));
            }
        }
    }
}
