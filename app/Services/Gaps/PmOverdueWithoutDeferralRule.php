<?php

namespace App\Services\Gaps;

use App\Models\PmDeferral;
use App\Models\PmPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * G5: a PM plan is overdue and has no approved deferral covering the present.
 *
 * A pending request does not silence the gap: only a supervisor's approval
 * does. An approved deferral becomes silent at its revised date and the gap
 * returns if the PM is still not completed.
 */
class PmOverdueWithoutDeferralRule implements GapRule
{
    public function code(): string
    {
        return 'G5';
    }

    public function title(): string
    {
        return 'PM overdue without an approved deferral';
    }

    public function evaluate(Carbon $now): array
    {
        $plans = PmPlan::query()
            ->active()
            ->whereNotNull('next_due_at')
            ->where('next_due_at', '<', $now)
            ->whereDoesntHave('deferrals', function (Builder $query) use ($now) {
                $query->where('status', PmDeferral::STATUS_APPROVED)
                    ->whereNotNull('approved_revised_due_at')
                    ->where('approved_revised_due_at', '>=', $now)
                    ->whereColumn('pm_deferrals.original_due_at', 'pm_plans.next_due_at');
            })
            ->with(['asset', 'category'])
            ->orderBy('next_due_at')
            ->orderBy('id')
            ->get();

        $findings = [];

        foreach ($plans as $plan) {
            $hours = (int) floor($plan->next_due_at->diffInHours($now, true));
            $age = $hours >= 24
                ? intdiv($hours, 24).' day(s)'
                : $hours.' hour(s)';

            $findings[] = new GapFindingData(
                'G5',
                'pm_plan',
                $plan->id,
                "PM plan \"{$plan->name}\" for {$plan->targetLabel()} was due "
                    .$plan->next_due_at->format('M d, Y H:i')." and is {$age} overdue with no approved deferral.",
                [
                    'pm_plan_id' => $plan->id,
                    'target_type' => $plan->targetType(),
                    'target_id' => $plan->asset_id ?? $plan->asset_category_id,
                    'next_due_at' => $plan->next_due_at->toIso8601String(),
                ],
                'Complete the PM, or submit a deferral and have a supervisor approve it.',
                'due:'.$plan->next_due_at->toIso8601String(),
            );
        }

        return $findings;
    }
}
