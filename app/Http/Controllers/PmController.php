<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\PmDeferral;
use App\Models\PmPlan;
use App\Models\User;
use App\Services\PmDeferralService;
use App\Services\PmScheduler;
use App\Services\PmService;
use App\Support\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * F12: PM plans, interval versions and the due engine.
 */
class PmController extends Controller
{
    private const MANAGE_ROLES = [
        Role::ENGINEER,
        Role::SUPERVISOR,
        Role::ADMINISTRATOR,
    ];

    /**
     * List every plan with its latest interval version and stored due date.
     */
    public function index(PmService $pmService, PmDeferralService $deferralService, PmScheduler $scheduler): View
    {
        $now = now();

        $plans = PmPlan::query()
            ->with([
                'asset', 'category', 'dueVersion', 'versions',
                'deferrals.requester', 'deferrals.decider',
            ])
            ->orderByRaw('next_due_at IS NULL')
            ->orderBy('next_due_at')
            ->get();

        $rows = $plans->map(function (PmPlan $plan) use ($pmService, $deferralService, $now) {
            $suggestionBase = $plan->next_due_at !== null && $plan->next_due_at->gt($now)
                ? $plan->next_due_at->copy()
                : $now->copy();

            return [
                'plan' => $plan,
                'latest_version' => $plan->versions->last(),
                'status' => $pmService->statusFor($plan, $now),
                'deferral' => $deferralService->summaryFor($plan, $now),
                'suggested_revised_at' => $suggestionBase->addDays(7),
            ];
        });

        $deferrals = PmDeferral::query()
            ->with(['plan.asset', 'plan.category', 'requester', 'decider'])
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->get();

        $blockingCalibrations = [];
        foreach ($deferrals->where('status', PmDeferral::STATUS_PENDING) as $deferral) {
            $block = $deferralService->blockingCalibrationFor($deferral->plan, $now);
            if ($block !== null) {
                $blockingCalibrations[$deferral->id] = $deferralService->blockingMessage($block);
            }
        }

        $summary = [
            'total' => $rows->count(),
            'overdue' => $rows->where('status.state', PmService::STATE_OVERDUE)->count(),
            'deferred' => $rows->where('deferral.state', 'deferred')->count(),
            'due_soon' => $rows->where('status.state', PmService::STATE_DUE_SOON)->count(),
            'inactive' => $rows->where('status.state', PmService::STATE_INACTIVE)->count(),
        ];

        $assets = Asset::query()->orderBy('name')->get();
        $categories = AssetCategory::query()->orderBy('name')->get();

        $schedule = null;
        $scheduleError = null;
        try {
            $schedule = $scheduler->build();
        } catch (\InvalidArgumentException $e) {
            $scheduleError = $e->getMessage();
        }

        return view('pm.plans', compact(
            'rows', 'summary', 'assets', 'categories', 'deferrals',
            'blockingCalibrations', 'schedule', 'scheduleError',
        ));
    }

    /**
     * Create a plan and its first interval version.
     */
    public function store(Request $request, PmService $pmService): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require($actor, 'create PM plans', ...self::MANAGE_ROLES);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'target' => ['required', 'string', 'regex:/^(asset|category):[0-9]+$/'],
            'interval_days' => ['required', 'integer', 'min:1', 'max:36500'],
            'duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'criticality_weight' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'effective_from' => ['nullable', 'date'],
            'last_completed_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        [$targetType, $targetId] = explode(':', $data['target'], 2);
        $targetId = (int) $targetId;

        if ($targetType === 'asset') {
            $asset = Asset::query()->find($targetId);
            $category = null;

            if ($asset === null) {
                return back()->withInput()->with('error', 'Select an existing asset for the PM plan.');
            }
        } else {
            $category = AssetCategory::query()->find($targetId);
            $asset = null;

            if ($category === null) {
                return back()->withInput()->with('error', 'Select an existing asset category for the PM plan.');
            }
        }

        try {
            $pmService->createPlan(
                $asset,
                $category,
                $data['name'],
                (int) $data['interval_days'],
                $request->filled('effective_from') ? Carbon::parse($data['effective_from']) : null,
                $request->filled('last_completed_at') ? Carbon::parse($data['last_completed_at']) : null,
                (int) $actor->getKey(),
                $data['notes'] ?? null,
                (int) ($data['duration_minutes'] ?? 60),
                (int) ($data['criticality_weight'] ?? 1),
                $actor,
            );
        } catch (\InvalidArgumentException|\LogicException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('pm.plans')
            ->with('success', 'PM plan created with its first interval version.');
    }

    /**
     * Append a new interval version without rewriting existing due dates.
     */
    public function storeVersion(Request $request, PmPlan $pmPlan, PmService $pmService): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require($actor, 'add PM interval versions', ...self::MANAGE_ROLES);

        $data = $request->validate([
            'interval_days' => ['required', 'integer', 'min:1', 'max:36500'],
            'effective_from' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $version = $pmService->addVersion(
                $pmPlan,
                (int) $data['interval_days'],
                $request->filled('effective_from') ? Carbon::parse($data['effective_from']) : null,
                (int) $actor->getKey(),
                $data['notes'] ?? null,
                $actor,
            );
        } catch (\InvalidArgumentException|\LogicException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with(
            'success',
            "Interval version v{$version->version_number} added. Existing due dates were not rewritten."
        );
    }

    /**
     * Record a completed PM and advance the due date.
     */
    public function complete(Request $request, PmPlan $pmPlan, PmService $pmService): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        Role::require($actor, 'complete PM plans', ...self::MANAGE_ROLES);

        $data = $request->validate([
            'completed_at' => ['nullable', 'date'],
        ]);

        try {
            $plan = $pmService->complete(
                $pmPlan,
                $request->filled('completed_at') ? Carbon::parse($data['completed_at']) : null,
                $actor,
            );
        } catch (\InvalidArgumentException|\LogicException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with(
            'success',
            'PM completion recorded. Next due '.$plan->next_due_at->format('M d, Y H:i').'.'
        );
    }
}
