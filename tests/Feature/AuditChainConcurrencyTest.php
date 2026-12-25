<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\AuditChainHead;
use App\Services\AuditChainService;
use Tests\Concerns\RunsProcessRaces;
use Tests\TestCase;

/** F26: verify the audit-head row lock with independent MariaDB connections. */
class AuditChainConcurrencyTest extends TestCase
{
    use RunsProcessRaces;

    private const PROCESS_COUNT = 20;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRaceDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownRaceDatabase();
        parent::tearDown();
    }

    public function test_race_worker_appends_and_reports_a_single_entry(): void
    {
        $result = $this->race([['test:audit-append-race', 'smoke-worker']])->first();

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $this->assertSame('smoke-worker', $result['json']['worker']);
        $this->assertSame(1, $result['json']['sequence']);
        $this->assertDatabaseHas('audit_entries', [
            'sequence' => 1,
            'event_type' => 'test.concurrent_audit_append',
        ]);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_concurrent_appends_form_one_contiguous_valid_chain(): void
    {
        if (env('RACE_DB') !== 'mysql') {
            $this->markTestSkipped('Set RACE_DB=mysql and provide a dedicated race database to exercise MariaDB row locking.');
        }

        $results = $this->race(collect(range(1, self::PROCESS_COUNT))
            ->map(fn (int $worker) => ['test:audit-append-race', "worker-{$worker}"])
            ->all());

        $this->assertSame([], $results->pluck('stderr')->filter()->values()->all(), 'No append process may crash.');
        $this->assertSame(
            self::PROCESS_COUNT,
            $results->filter(fn (array $result) => $result['exit'] === 0)->count(),
            'Every concurrent append should succeed.'
        );
        $this->assertSame(
            collect(range(1, self::PROCESS_COUNT))->map(fn (int $worker) => "worker-{$worker}")->sort()->values()->all(),
            $results->pluck('json.worker')->sort()->values()->all(),
            'Each worker should return its own append result.'
        );

        $entries = AuditEntry::query()
            ->where('event_type', 'test.concurrent_audit_append')
            ->orderBy('sequence')
            ->get();

        $this->assertCount(self::PROCESS_COUNT, $entries);
        $this->assertSame(
            range(1, self::PROCESS_COUNT),
            $entries->pluck('sequence')->map(fn ($sequence) => (int) $sequence)->all()
        );
        $this->assertSame(self::PROCESS_COUNT, (int) AuditChainHead::query()->findOrFail(1)->last_sequence);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }
}
