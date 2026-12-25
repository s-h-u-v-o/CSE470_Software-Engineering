<?php

namespace App\Console\Commands;

use App\Services\AuditChainService;
use Illuminate\Console\Command;

/** Test worker for concurrent audit-chain append verification. */
class AuditAppendRaceCommand extends Command
{
    protected $signature = 'test:audit-append-race {label : Unique worker label}
        {--start-at= : Unix time (float) to synchronize competing processes}';

    protected $description = 'Append one test event for the audit-chain concurrency test.';

    public function handle(AuditChainService $audit): int
    {
        if (!app()->environment('testing')) {
            $this->error('This command is only available in the testing environment.');

            return self::FAILURE;
        }

        if ($startAt = (float) $this->option('start-at')) {
            while (($wait = $startAt - microtime(true)) > 0) {
                usleep((int) min($wait * 1_000_000, 50_000));
            }
        }

        $label = (string) $this->argument('label');
        $entry = $audit->append('test.concurrent_audit_append', ['worker' => $label]);
        $this->line(json_encode([
            'worker' => $label,
            'sequence' => $entry->sequence,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
