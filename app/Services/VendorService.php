<?php

namespace App\Services;

use App\Exceptions\VendorLogRejected;
use App\Models\Ticket;
use App\Models\Vendor;
use App\Models\VendorServiceLog;
use App\Support\AuditTimestamp;
use App\Support\LocksTickets;
use App\Support\Role;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * F21: vendor service log and scorecard.
 *
 * A visit is logged in three steps, each recorded once and audited:
 *   call (vendor contacted) -> arrival -> outcome (resolved / not resolved).
 * Times may be entered after the fact but never in the future, and each step
 * must not be earlier than the one before it.
 *
 * The scorecard uses only these records. Times are whole minutes (floored).
 * Median of an even count = floor of the mean of the two middle values.
 * Rates and ranks appear only for vendors with at least vendors.min_sample
 * finished visits, and ranks only when two or more vendors qualify.
 */
class VendorService
{
    use LocksTickets;

    public const OUTCOMES = ['resolved', 'not_resolved'];

    public function __construct(private AuditChainService $audit)
    {
    }

    public function createVendor(User $actor, string $name, ?string $contact = null): Vendor
    {
        Role::require($actor, 'add vendors', Role::SUPERVISOR, Role::ADMINISTRATOR);
        $name = trim($name);
        if ($name === '') {
            throw new VendorLogRejected('A vendor name is required.');
        }

        return DB::transaction(function () use ($actor, $name, $contact) {
            if (Vendor::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw new VendorLogRejected("A vendor named '{$name}' already exists.");
            }
            $vendor = Vendor::create(['name' => $name, 'contact' => $contact ? trim($contact) : null, 'is_active' => true, 'created_by' => $actor->id]);
            $this->audit->append('vendor.created', ['vendor_id' => $vendor->id, 'name' => $vendor->name], $actor, $vendor);

            return $vendor;
        });
    }

    public function logCall(Vendor $vendor, User $actor, CarbonInterface $calledAt, ?Ticket $ticket = null, ?string $notes = null): VendorServiceLog
    {
        Role::require($actor, 'log vendor visits', Role::ENGINEER, Role::SUPERVISOR);
        $called = $this->toWholeMinute($calledAt);
        $this->assertNotFuture($called, 'call');
        if (!$vendor->is_active) {
            throw new VendorLogRejected("Vendor '{$vendor->name}' is inactive.");
        }

        return DB::transaction(function () use ($vendor, $actor, $called, $ticket, $notes) {
            if ($ticket) {
                $this->lockTicket($ticket->id);
            }
            $log = VendorServiceLog::create([
                'vendor_id' => $vendor->id,
                'ticket_id' => $ticket?->id,
                'called_at' => $called,
                'called_by' => $actor->id,
                'outcome' => 'pending',
                'notes' => $notes,
            ]);
            $this->audit->append('vendor.called', $this->payload($log), $actor, $log);

            return $log;
        });
    }

    public function recordArrival(VendorServiceLog $log, User $actor, CarbonInterface $arrivedAt, ?string $technician = null): VendorServiceLog
    {
        Role::require($actor, 'log vendor visits', Role::ENGINEER, Role::SUPERVISOR);
        $arrived = $this->toWholeMinute($arrivedAt);
        $this->assertNotFuture($arrived, 'arrival');

        return $this->changeVisit($log, $actor, 'vendor.arrived', function (VendorServiceLog $visit) use ($actor, $arrived, $technician) {
            if ($visit->arrived_at) {
                throw new VendorLogRejected("Arrival for visit #{$visit->id} was already recorded.");
            }
            if ($arrived->lt($visit->called_at)) {
                throw new VendorLogRejected("Arrival cannot be before the call ({$visit->called_at->format('Y-m-d H:i')}).");
            }
            $visit->fill(['arrived_at' => $arrived, 'technician' => $technician, 'arrival_recorded_by' => $actor->id]);
        });
    }

    public function recordOutcome(VendorServiceLog $log, User $actor, string $outcome, CarbonInterface $closedAt, ?string $notes = null): VendorServiceLog
    {
        Role::require($actor, 'log vendor visits', Role::ENGINEER, Role::SUPERVISOR);
        if (!in_array($outcome, self::OUTCOMES, true)) {
            throw new VendorLogRejected("Outcome must be 'resolved' or 'not_resolved'.");
        }
        $closed = $this->toWholeMinute($closedAt);
        $this->assertNotFuture($closed, 'outcome');

        return $this->changeVisit($log, $actor, 'vendor.visit_closed', function (VendorServiceLog $visit) use ($actor, $outcome, $closed, $notes) {
            if ($visit->outcome !== 'pending') {
                throw new VendorLogRejected("Visit #{$visit->id} is already closed as {$visit->outcome}.");
            }
            if (!$visit->arrived_at) {
                throw new VendorLogRejected("Record the vendor's arrival for visit #{$visit->id} first.");
            }
            if ($closed->lt($visit->arrived_at)) {
                throw new VendorLogRejected("The outcome cannot be before the arrival ({$visit->arrived_at->format('Y-m-d H:i')}).");
            }
            $visit->fill(['outcome' => $outcome, 'closed_at' => $closed, 'closed_by' => $actor->id,
                'notes' => $this->appendNote($visit->notes, $notes)]);
        });
    }

    /**
     * @return array{min_sample: int, rows: list<array<string, mixed>>, ranked: bool}
     */
    public function scorecard(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $min = (int) config('vendors.min_sample', 5);
        $rows = [];
        foreach (Vendor::orderBy('name')->get() as $vendor) {
            $rows[] = $this->scorecardRow($vendor, $this->visitsCalledIn($vendor, $from, $to), $min);
        }
        $ranked = $this->rankVendorsWithEnoughData($rows);

        return ['min_sample' => $min, 'rows' => $rows, 'ranked' => $ranked];
    }

    /** Integer median; even counts use floor((a + b) / 2) of the two middle values. */
    public static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        $values = array_map('intval', $values);
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : intdiv($values[$mid - 1] + $values[$mid], 2);
    }

    // ---------------------------------------------------------------------

    private function visitsCalledIn(Vendor $vendor, ?CarbonInterface $from, ?CarbonInterface $to): Collection
    {
        return VendorServiceLog::where('vendor_id', $vendor->id)
            ->when($from, fn ($q) => $q->where('called_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('called_at', '<', $to))
            ->get();
    }

    /** One vendor's figures, computed only from its logged visits. */
    private function scorecardRow(Vendor $vendor, Collection $visits, int $minSample): array
    {
        $response = $visits->map->responseMinutes()->filter(fn ($m) => $m !== null)->values()->all();
        $resolution = $visits->map->resolutionMinutes()->filter(fn ($m) => $m !== null)->values()->all();
        $resolved = $visits->where('outcome', 'resolved')->count();
        $notResolved = $visits->where('outcome', 'not_resolved')->count();
        $finished = $resolved + $notResolved;
        $sufficient = $finished >= $minSample;

        return [
            'vendor' => $vendor,
            'calls' => $visits->count(),
            'awaiting_arrival' => $visits->whereNull('arrived_at')->count(),
            'open' => $visits->where('outcome', 'pending')->count(),
            'resolved' => $resolved,
            'not_resolved' => $notResolved,
            'finished' => $finished,
            'median_response_minutes' => self::median($response),
            'max_response_minutes' => $response === [] ? null : max($response),
            'median_resolution_minutes' => self::median($resolution),
            'sample_sufficient' => $sufficient,
            'resolution_rate_percent' => $sufficient && $finished > 0 ? intdiv($resolved * 100, $finished) : null,
            'rank' => null,
        ];
    }

    /**
     * No ranking claims from tiny samples: only vendors with enough finished visits are
     * ranked, and only when at least two qualify. Sets 'rank' on those rows.
     * Order: fastest median response, then fastest median resolution, then name.
     *
     * @return bool whether a ranking was made
     */
    private function rankVendorsWithEnoughData(array &$rows): bool
    {
        $eligible = array_keys(array_filter($rows, fn ($row) => $row['sample_sufficient'] && $row['median_response_minutes'] !== null));
        if (count($eligible) < 2) {
            return false;
        }

        $sortKey = fn (array $row) => [$row['median_response_minutes'], $row['median_resolution_minutes'] ?? PHP_INT_MAX, $row['vendor']->name];
        usort($eligible, fn ($a, $b) => $sortKey($rows[$a]) <=> $sortKey($rows[$b]));
        foreach ($eligible as $position => $index) {
            $rows[$index]['rank'] = $position + 1;
        }

        return true;
    }

    /** New outcome notes go on a new line after any notes from the call. */
    private function appendNote(?string $existing, ?string $new): ?string
    {
        return trim(implode("\n", array_filter([$existing, $new]))) ?: null;
    }

    /** Lock the visit (and its ticket), apply one change, save it and audit it. */
    private function changeVisit(VendorServiceLog $log, User $actor, string $auditType, callable $change): VendorServiceLog
    {
        return DB::transaction(function () use ($log, $actor, $auditType, $change) {
            if ($log->ticket_id) {
                Ticket::whereKey($log->ticket_id)->lockForUpdate()->first();
            }
            $locked = VendorServiceLog::whereKey($log->id)->lockForUpdate()->firstOrFail();
            $change($locked);
            $locked->save();
            $this->audit->append($auditType, $this->payload($locked), $actor, $locked);

            $log->setRawAttributes($locked->getAttributes(), true);

            return $log;
        });
    }

    private function toWholeMinute(CarbonInterface $at): Carbon
    {
        return Carbon::instance($at)->copy()->startOfMinute();
    }

    private function assertNotFuture(Carbon $at, string $what): void
    {
        if ($at->gt(now())) {
            throw new VendorLogRejected("The {$what} time cannot be in the future.");
        }
    }

    private function payload(VendorServiceLog $log): array
    {
        return [
            'visit_id' => $log->id,
            'vendor_id' => $log->vendor_id,
            'ticket_id' => $log->ticket_id,
            'called_at' => AuditTimestamp::format($log->called_at),
            'arrived_at' => AuditTimestamp::format($log->arrived_at),
            'outcome' => $log->outcome,
            'closed_at' => AuditTimestamp::format($log->closed_at),
        ];
    }
}
