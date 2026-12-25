<?php

namespace App\Services;

use App\Models\GapFinding;
use App\Services\Gaps\CalibrationOverdueRule;
use App\Services\Gaps\CommissionedWithoutChecklistRule;
use App\Services\Gaps\ContradictoryRecordsRule;
use App\Services\Gaps\CrateTooLongRule;
use App\Services\Gaps\GapFindingData;
use App\Services\Gaps\GapRule;
use App\Services\Gaps\InvalidRosteredAuthorizationRule;
use App\Services\Gaps\PmOverdueWithoutDeferralRule;
use App\Services\Gaps\RepeatedFailuresRule;
use App\Services\Gaps\SlaBreachWithoutEscalationRule;
use App\Services\Gaps\TicketUnassignedRule;
use App\Services\Gaps\WarrantyExpiredBeforeUseRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * F25: gap detection engine.
 *
 * Rules are enabled only after their required source module is available.
 *
 * A finding names the records involved. It does not claim a physical fault.
 */
class GapDetector
{
    /** @var list<GapRule> */
    private array $rules;

    public function __construct(
        CrateTooLongRule $g1,
        WarrantyExpiredBeforeUseRule $g2,
        TicketUnassignedRule $g3,
        SlaBreachWithoutEscalationRule $g4,
        PmOverdueWithoutDeferralRule $g5,
        CalibrationOverdueRule $g6,
        CommissionedWithoutChecklistRule $g7,
        ContradictoryRecordsRule $g8,
        RepeatedFailuresRule $g9,
        InvalidRosteredAuthorizationRule $g10,
    ) {
        $this->rules = [$g1, $g2, $g3, $g4, $g5, $g6, $g7, $g8, $g9, $g10];
    }

    /** @return list<string> */
    public function enabledCodes(): array
    {
        return array_map(fn (GapRule $rule) => $rule->code(), $this->rules);
    }

    /**
     * Evaluate all enabled rules without saving anything.
     *
     * @return array{findings: list<GapFindingData>, enabled: list<string>, not_enabled: array<string, string>}
     */
    public function detect(?Carbon $now = null): array
    {
        $now ??= now();
        $findings = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->evaluate($now) as $finding) {
                $findings[] = $finding;
            }
        }

        return [
            'findings' => $findings,
            'enabled' => $this->enabledCodes(),
            'not_enabled' => [],
        ];
    }

    /**
     * Detect and persist. Findings that disappeared are marked resolved, and a
     * finding that comes back is reopened. Open findings of codes that are not enabled are left alone.
     */
    public function scan(?Carbon $now = null): array
    {
        $now ??= now();
        $result = $this->detect($now);

        DB::transaction(function () use ($result, $now) {
            $seen = [];
            foreach ($result['findings'] as $finding) {
                $fingerprint = $finding->fingerprint();
                $seen[] = $fingerprint;

                $attributes = [
                    'code' => $finding->code,
                    'subject_type' => $finding->subjectType,
                    'subject_id' => $finding->subjectId,
                    'message' => $finding->message,
                    'records' => $finding->records,
                    'next_step' => $finding->nextStep,
                    'last_seen_at' => $now,
                    'resolved_at' => null,
                ];

                $existing = GapFinding::query()->where('fingerprint', $fingerprint)->first();
                if ($existing) {
                    $existing->update($attributes);
                } else {
                    GapFinding::create($attributes + ['fingerprint' => $fingerprint, 'first_detected_at' => $now]);
                }
            }

            GapFinding::query()
                ->whereNull('resolved_at')
                ->whereIn('code', $result['enabled'])
                ->whereNotIn('fingerprint', $seen)
                ->update(['resolved_at' => $now]);
        });

        return $result;
    }
}
