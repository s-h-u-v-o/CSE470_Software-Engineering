@extends('layouts.app')

@section('title', 'PM Plans')
@section('header', 'Preventive Maintenance Plans')

@section('content')
@php
    $humanize = function (?int $minutes): string {
        if ($minutes === null) {
            return 'Ã¢â‚¬â€';
        }

        $m = abs($minutes);

        if ($m < 60) {
            return $m.' min';
        }

        $h = intdiv($m, 60);
        $rem = $m % 60;

        if ($h < 24) {
            return $h.' h'.($rem > 0 ? ' '.$rem.' min' : '');
        }

        $d = intdiv($h, 24);
        $remH = $h % 24;

        return $d.' d'.($remH > 0 ? ' '.$remH.' h' : '');
    };

    $stateStyles = [
        'overdue' => 'bg-rose-100 text-rose-800',
        'due_soon' => 'bg-amber-100 text-amber-800',
        'scheduled' => 'bg-emerald-100 text-emerald-800',
        'inactive' => 'bg-slate-200 text-slate-700',
        'no_due_date' => 'bg-slate-200 text-slate-700',
    ];

    $stateLabels = [
        'overdue' => 'Overdue',
        'due_soon' => 'Due soon',
        'scheduled' => 'Scheduled',
        'inactive' => 'Inactive',
        'no_due_date' => 'No due date',
    ];

    $deferralStyles = [
        'deferred' => 'bg-sky-100 text-sky-800',
        'pending' => 'bg-amber-100 text-amber-800',
        'expired' => 'bg-slate-200 text-slate-700',
        'rejected' => 'bg-rose-100 text-rose-800',
        'none' => 'bg-slate-100 text-slate-500',
    ];

    $deferralLabels = [
        'deferred' => 'Deferred',
        'pending' => 'Pending approval',
        'expired' => 'Deferral expired',
        'rejected' => 'Request rejected',
        'none' => 'None',
    ];

    $nowInput = now()->format('Y-m-d\TH:i');
@endphp

<div class="space-y-6">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach([
            ['label' => 'Total plans', 'value' => $summary['total'], 'tone' => 'text-slate-900'],
            ['label' => 'Overdue', 'value' => $summary['overdue'], 'tone' => 'text-rose-700'],
            ['label' => 'Deferred', 'value' => $summary['deferred'], 'tone' => 'text-sky-700'],
            ['label' => 'Due within 7 days', 'value' => $summary['due_soon'], 'tone' => 'text-amber-700'],
            ['label' => 'Inactive', 'value' => $summary['inactive'], 'tone' => 'text-slate-500'],
        ] as $card)
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-sm font-medium text-slate-500">{{ $card['label'] }}</p>
                <p class="mt-2 text-3xl font-semibold {{ $card['tone'] }}">{{ $card['value'] }}</p>
            </div>
        @endforeach
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-col gap-2 border-b border-slate-200 pb-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">F14 â€” PM scheduler (weighted tardiness)</h3>
                <p class="mt-1 text-sm text-slate-500">
                    Schedules active PM plans with a due date. Objective: minimize
                    <span class="font-medium">total weighted tardiness</span>
                    T = &Sigma; w<sub>i</sub> &times; max(0, C<sub>i</sub> - D<sub>i</sub>).
                    Constraints: authorized biomedical engineer, rostered shift, operating window, no double-booking.
                </p>
            </div>
            @if($schedule)
                <span class="w-fit rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-700">
                    Horizon: {{ $schedule['as_of']->format('M d, Y H:i') }} to {{ $schedule['horizon_end']->format('M d, Y H:i') }}
                </span>
            @endif
        </div>

        @if($scheduleError)
            <div class="mt-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{{ $scheduleError }}</div>
        @elseif(! $schedule || count($schedule['tasks']) === 0)
            <p class="mt-4 text-sm text-slate-500">No active PM plans with a due date are available to schedule.</p>
        @else
            @php $cmp = $schedule['comparison']; @endphp
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Naive baseline (EDD, 1 engineer)</p>
                    <p class="mt-2 text-2xl font-semibold text-slate-900">{{ $cmp['baseline_objective'] }}</p>
                    <p class="text-xs text-slate-500">Weighted tardiness (constraint-blind)</p>
                </div>
                <div class="rounded-lg border border-teal-200 bg-teal-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-teal-700">Greedy priority (constraint-aware)</p>
                    <p class="mt-2 text-2xl font-semibold text-teal-900">{{ $cmp['greedy_objective'] }}</p>
                    <p class="text-xs text-teal-700">Baseline delta: {{ $cmp['greedy_beats_baseline_by'] }} (baseline may be infeasible)</p>
                </div>
                <div class="rounded-lg border border-indigo-200 bg-indigo-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-indigo-700">Brute-force optimum</p>
                    <p class="mt-2 text-2xl font-semibold text-indigo-900">{{ $cmp['brute_force_objective'] ?? 'N/A' }}</p>
                    <p class="text-xs text-indigo-700">
                        @if($cmp['brute_force_eligible'])
                            Exact for {{ count($schedule['tasks']) }} task(s) (<= 6)
                        @else
                            Only runs for instances of 6 tasks or fewer
                        @endif
                    </p>
                </div>
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-amber-700">Optimality gap (greedy vs optimum)</p>
                    <p class="mt-2 text-2xl font-semibold text-amber-900">
                        {{ $cmp['optimality_gap_percent'] === null ? 'N/A' : $cmp['optimality_gap_percent'].'%' }}
                    </p>
                    <p class="text-xs text-amber-700">
                        @if($cmp['brute_force_objective'] === null)
                            Add brute force on a <= 6 task instance.
                        @elseif($cmp['optimality_gap_percent'] === 0.0)
                            Greedy matches the optimum on this instance.
                        @else
                            Lower is better; 0% means optimal.
                        @endif
                    </p>
                </div>
            </div>

            <div class="mt-4 overflow-x-auto">
                <p class="mb-2 text-sm font-semibold text-slate-800">Greedy schedule (conflict-free, used for operations)</p>
                <table class="w-full border-collapse text-left text-sm">
                    <thead>
                        <tr class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                            <th class="px-4 py-3 font-semibold">Task</th>
                            <th class="px-4 py-3 font-semibold">Engineer</th>
                            <th class="px-4 py-3 font-semibold">Start / End</th>
                            <th class="px-4 py-3 font-semibold">Due (effective)</th>
                            <th class="px-4 py-3 font-semibold">W</th>
                            <th class="px-4 py-3 font-semibold">Tardiness</th>
                            <th class="px-4 py-3 font-semibold">W x T</th>
                            <th class="px-4 py-3 font-semibold">Note</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($schedule['greedy'] as $row)
                            <tr class="{{ ($row['status'] ?? '') === 'unscheduled' ? 'bg-rose-50' : '' }}">
                                <td class="px-4 py-3">
                                    <div class="font-medium text-slate-900">{{ $row['plan_name'] }}</div>
                                    <div class="text-xs text-slate-500">{{ $row['target'] }} / {{ $row['category_name'] }} / {{ $row['duration_minutes'] }} min</div>
                                </td>
                                <td class="px-4 py-3 text-slate-700">{{ $row['engineer_name'] }}</td>
                                <td class="px-4 py-3 text-slate-700">
                                    @if($row['start_at'])
                                        <div>{{ $row['start_at']->format('M d, H:i') }}</div>
                                        <div class="text-xs text-slate-500">to {{ $row['end_at']->format('M d, H:i') }}</div>
                                    @else
                                        <span class="text-rose-700">Not scheduled</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-700">
                                    <div>{{ $row['due_at']->format('M d, H:i') }}</div>
                                    @if($row['deferred'])
                                        <div class="text-xs text-sky-700">deferred (original {{ $row['original_due_at']?->format('M d, H:i') }})</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-slate-700">{{ $row['weight'] }}</td>
                                <td class="px-4 py-3 {{ $row['tardiness_minutes'] > 0 ? 'font-medium text-rose-700' : 'text-emerald-700' }}">{{ $row['tardiness_minutes'] }} min</td>
                                <td class="px-4 py-3 {{ $row['weighted_tardiness'] > 0 ? 'font-medium text-rose-700' : 'text-emerald-700' }}">{{ $row['weighted_tardiness'] }}</td>
                                <td class="px-4 py-3 text-xs text-slate-500">{{ $row['note'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <details class="mt-4 rounded-lg border border-slate-200">
                <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-slate-700">Show baseline and brute-force comparison</summary>
                <div class="space-y-4 border-t border-slate-200 p-4">
                    <div>
                        <p class="mb-2 text-sm font-semibold text-slate-800">Naive earliest-due baseline (ignores skills/roster/windows)</p>
                        <div class="overflow-x-auto">
                            <table class="w-full border-collapse text-left text-xs">
                                <thead><tr class="bg-slate-50 text-slate-500"><th class="px-3 py-2">Task</th><th class="px-3 py-2">Start/End</th><th class="px-3 py-2">Due</th><th class="px-3 py-2">W</th><th class="px-3 py-2">Tardiness</th><th class="px-3 py-2">W x T</th></tr></thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach($schedule['baseline'] as $row)
                                        <tr>
                                            <td class="px-3 py-2">{{ $row['plan_name'] }}</td>
                                            <td class="px-3 py-2">{{ $row['start_at']?->format('M d, H:i') }} - {{ $row['end_at']?->format('M d, H:i') }}</td>
                                            <td class="px-3 py-2">{{ $row['due_at']->format('M d, H:i') }}</td>
                                            <td class="px-3 py-2">{{ $row['weight'] }}</td>
                                            <td class="px-3 py-2">{{ $row['tardiness_minutes'] }} min</td>
                                            <td class="px-3 py-2">{{ $row['weighted_tardiness'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div>
                        <p class="mb-2 text-sm font-semibold text-slate-800">Brute-force optimum (small instances only)</p>
                        @if(! $schedule['brute_force'])
                            <p class="text-sm text-slate-500">Brute force runs only when there are 6 or fewer schedulable tasks. Current instance has {{ count($schedule['tasks']) }} tasks.</p>
                        @else
                            <div class="overflow-x-auto">
                                <table class="w-full border-collapse text-left text-xs">
                                    <thead><tr class="bg-slate-50 text-slate-500"><th class="px-3 py-2">Task</th><th class="px-3 py-2">Engineer</th><th class="px-3 py-2">Start/End</th><th class="px-3 py-2">Due</th><th class="px-3 py-2">W</th><th class="px-3 py-2">Tardiness</th><th class="px-3 py-2">W x T</th></tr></thead>
                                    <tbody class="divide-y divide-slate-100">
                                        @foreach($schedule['brute_force'] as $row)
                                            <tr>
                                                <td class="px-3 py-2">{{ $row['plan_name'] }}</td>
                                                <td class="px-3 py-2">{{ $row['engineer_name'] }}</td>
                                                <td class="px-3 py-2">{{ $row['start_at']?->format('M d, H:i') }} - {{ $row['end_at']?->format('M d, H:i') }}</td>
                                                <td class="px-3 py-2">{{ $row['due_at']->format('M d, H:i') }}</td>
                                                <td class="px-3 py-2">{{ $row['weight'] }}</td>
                                                <td class="px-3 py-2">{{ $row['tardiness_minutes'] }} min</td>
                                                <td class="px-3 py-2">{{ $row['weighted_tardiness'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                    <div class="text-xs text-slate-500">
                        <p class="font-medium text-slate-700">Engineers considered ({{ count($schedule['engineers']) }})</p>
                        <ul class="mt-1 list-disc pl-5">
                            @forelse($schedule['engineers'] as $eng)
                                <li>{{ $eng['name'] }} â€” categories: {{ implode(', ', $eng['category_names'] ?: ['none']) }}; available {{ $eng['available_minutes'] }} min in horizon.</li>
                            @empty
                                <li>No biomedical engineers found.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>
            </details>
        @endif
    </div>
    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="mb-4">
            <h3 class="text-lg font-semibold text-slate-800">Create a PM plan</h3>
            <p class="mt-1 text-sm text-slate-500">
                A plan targets one asset or one whole asset category. The first interval version
                is created with the plan.
            </p>
        </div>

        <form method="POST" action="{{ route('pm.plans.store') }}" class="grid grid-cols-1 gap-4 lg:grid-cols-6">
            @csrf

            <div class="lg:col-span-2">
                <label for="name" class="mb-1 block text-sm font-medium text-slate-700">Plan name</label>
                <input id="name" name="name" type="text" value="{{ old('name') }}" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div class="lg:col-span-2">
                <label for="target" class="mb-1 block text-sm font-medium text-slate-700">Applies to</label>
                <select id="target" name="target" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                    <optgroup label="Assets">
                        @foreach($assets as $asset)
                            <option value="asset:{{ $asset->id }}" @selected(old('target') === 'asset:'.$asset->id)>
                                {{ $asset->name }}
                            </option>
                        @endforeach
                    </optgroup>
                    <optgroup label="Asset categories">
                        @foreach($categories as $category)
                            <option value="category:{{ $category->id }}" @selected(old('target') === 'category:'.$category->id)>
                                {{ $category->name }} (all assets)
                            </option>
                        @endforeach
                    </optgroup>
                </select>
            </div>

            <div>
                <label for="interval_days" class="mb-1 block text-sm font-medium text-slate-700">Interval (days)</label>
                <input id="interval_days" name="interval_days" type="number" min="1" max="36500"
                    value="{{ old('interval_days', 90) }}" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div>
                <label for="duration_minutes" class="mb-1 block text-sm font-medium text-slate-700">Duration (minutes)</label>
                <input id="duration_minutes" name="duration_minutes" type="number" min="1" max="1440"
                    value="{{ old('duration_minutes', 60) }}" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div>
                <label for="criticality_weight" class="mb-1 block text-sm font-medium text-slate-700">Criticality weight</label>
                <input id="criticality_weight" name="criticality_weight" type="number" min="1" max="10"
                    value="{{ old('criticality_weight', 1) }}" required
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div>
                <label for="last_completed_at" class="mb-1 block text-sm font-medium text-slate-700">Last PM (optional)</label>
                <input id="last_completed_at" name="last_completed_at" type="datetime-local" value="{{ old('last_completed_at') }}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div class="lg:col-span-2">
                <label for="effective_from" class="mb-1 block text-sm font-medium text-slate-700">First version effective from (optional)</label>
                <input id="effective_from" name="effective_from" type="datetime-local" value="{{ old('effective_from') }}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div class="lg:col-span-4">
                <label for="notes" class="mb-1 block text-sm font-medium text-slate-700">Notes (optional)</label>
                <input id="notes" name="notes" type="text" value="{{ old('notes') }}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>

            <div class="flex items-end">
                <button type="submit" class="w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-teal-700">
                    Create plan
                </button>
            </div>
        </form>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-2 border-b border-slate-200 bg-slate-50 px-6 py-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">Plans and due dates</h3>
                <p class="mt-1 text-sm text-slate-500">
                    The due date is computed from the last completed PM plus the interval version
                    in effect at that completion. Changing the interval never rewrites a stored due date.
                </p>
            </div>
            <span class="w-fit rounded-full bg-slate-200 px-3 py-1 text-xs font-medium text-slate-700">
                As of {{ now()->format('M d, Y H:i') }}
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
                <thead>
                    <tr class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                        <th class="px-6 py-4 font-semibold">Plan</th>
                        <th class="px-6 py-4 font-semibold">Latest interval</th>
                        <th class="px-6 py-4 font-semibold">Last PM</th>
                        <th class="px-6 py-4 font-semibold">Next due</th>
                        <th class="px-6 py-4 font-semibold">Due version</th>
                        <th class="px-6 py-4 font-semibold">Deferral</th>
                        <th class="px-6 py-4 font-semibold">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        @php
                            $plan = $row['plan'];
                            $version = $row['latest_version'];
                            $status = $row['status'];
                            $due = $plan->dueVersion;
                        @endphp
                        <tr class="align-top transition-colors hover:bg-slate-50">
                            <td class="px-6 py-4">
                                <div class="font-medium text-slate-900">{{ $plan->name }}</div>
                                <div class="text-sm text-slate-500">{{ $plan->targetLabel() }}</div>
                                <div class="text-xs text-slate-400">
                                    {{ $plan->targetType() === 'asset' ? 'Asset plan' : 'Category plan' }}
                                    &middot; {{ $plan->duration_minutes }} min &middot; w={{ $plan->criticality_weight }}
                                </div>
                            </td>

                            <td class="px-6 py-4">
                                @if($version)
                                    <div class="text-sm font-medium text-slate-800">
                                        v{{ $version->version_number }} Ã‚Â· {{ $version->interval_days }} days
                                    </div>
                                    <div class="text-xs text-slate-500">
                                        effective {{ $version->effective_from->format('M d, Y H:i') }}
                                    </div>
                                @else
                                    <span class="text-sm text-slate-400">No version</span>
                                @endif
                            </td>

                            <td class="px-6 py-4 text-sm text-slate-700">
                                {{ $plan->last_completed_at?->format('M d, Y H:i') ?? 'Not recorded' }}
                            </td>

                            <td class="px-6 py-4">
                                <div class="text-sm font-medium text-slate-800">
                                    {{ $status['due_at']?->format('M d, Y H:i') ?? 'Not scheduled' }}
                                </div>
                                @if($status['state'] === 'overdue')
                                    <div class="text-xs text-rose-700">Overdue by {{ $humanize($status['minutes_until_due']) }}</div>
                                @elseif($status['due_at'])
                                    <div class="text-xs text-slate-500">Due in {{ $humanize($status['minutes_until_due']) }}</div>
                                @endif
                            </td>

                            <td class="px-6 py-4 text-sm text-slate-700">
                                @if($due)
                                    <div>v{{ $due->version_number }} Ã‚Â· {{ $due->interval_days }} days</div>
                                @else
                                    <span class="text-slate-400">Ã¢â‚¬â€</span>
                                @endif
                            </td>

                            <td class="px-6 py-4">
                                @php
                                    $deferral = $row['deferral'];
                                @endphp
                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium {{ $deferralStyles[$deferral['state']] ?? 'bg-slate-100 text-slate-500' }}">
                                    {{ $deferralLabels[$deferral['state']] ?? ucfirst($deferral['state']) }}
                                </span>
                                @if($deferral['state'] === 'deferred' && $deferral['active'])
                                    <div class="mt-1 text-xs text-sky-700">
                                        Revised to {{ $deferral['active']->approved_revised_due_at->format('M d, Y H:i') }}
                                    </div>
                                @elseif($deferral['state'] === 'pending' && $deferral['pending'])
                                    <div class="mt-1 text-xs text-amber-700">
                                        Awaiting decision since {{ $deferral['pending']->requested_at->format('M d, Y') }}
                                    </div>
                                @elseif($deferral['state'] === 'rejected')
                                    <div class="mt-1 text-xs text-rose-700">Original due date still applies.</div>
                                @elseif($deferral['state'] === 'expired')
                                    <div class="mt-1 text-xs text-slate-500">Revised date passed; PM still due.</div>
                                @endif
                            </td>

                            <td class="px-6 py-4">
                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium {{ $stateStyles[$status['state']] ?? 'bg-slate-200 text-slate-700' }}">
                                    {{ $stateLabels[$status['state']] ?? ucfirst(str_replace('_', ' ', $status['state'])) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-6 py-10 text-center text-slate-500">
                                No PM plans yet. Create one above to start tracking due dates.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="space-y-4">
        <div>
            <h3 class="text-lg font-semibold text-slate-800">Record maintenance activity</h3>
            <p class="mt-1 text-sm text-slate-500">
                Completing a PM advances the due date from the completion time. Adding a version
                changes future intervals only.
            </p>
        </div>

        @forelse($rows as $row)
            @php
                $plan = $row['plan'];
                $latest = $row['latest_version'];
            @endphp
            <details class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-6 py-4">
                    <div>
                        <span class="font-medium text-slate-900">{{ $plan->name }}</span>
                        <span class="ml-2 text-sm text-slate-500">{{ $plan->targetLabel() }}</span>
                    </div>
                    <span class="text-xs text-slate-500">
                        {{ $plan->versions->count() }} version{{ $plan->versions->count() === 1 ? '' : 's' }}
                    </span>
                </summary>

                <div class="grid grid-cols-1 gap-6 border-t border-slate-200 px-6 py-5 lg:grid-cols-2">
                    <form method="POST" action="{{ route('pm.plans.complete', $plan) }}" class="space-y-3">
                        @csrf
                        <p class="text-sm font-semibold text-slate-800">Record a completed PM</p>
                        <div>
                            <label for="completed_at_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">Completed at</label>
                            <input id="completed_at_{{ $plan->id }}" name="completed_at" type="datetime-local"
                                value="{{ $nowInput }}"
                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                        </div>
                        <button type="submit" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-emerald-700">
                            Complete PM
                        </button>
                    </form>

                    <form method="POST" action="{{ route('pm.plans.versions.store', $plan) }}" class="space-y-3">
                        @csrf
                        <p class="text-sm font-semibold text-slate-800">Add an interval version</p>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label for="interval_days_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">New interval (days)</label>
                                <input id="interval_days_{{ $plan->id }}" name="interval_days" type="number" min="1" max="36500"
                                    value="{{ $latest?->interval_days ?? 90 }}" required
                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                            </div>
                            <div>
                                <label for="effective_from_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">Effective from</label>
                                <input id="effective_from_{{ $plan->id }}" name="effective_from" type="datetime-local"
                                    value="{{ $nowInput }}"
                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                            </div>
                        </div>
                        <div>
                            <label for="notes_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">Reason / notes (optional)</label>
                            <input id="notes_{{ $plan->id }}" name="notes" type="text"
                                class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                        </div>
                        <button type="submit" class="rounded-lg bg-sky-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-sky-700">
                            Add version
                        </button>
                    </form>
                </div>

                <div class="border-t border-slate-200 px-6 py-5">
                    @php
                        $deferral = $row['deferral'];
                    @endphp
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <p class="text-sm font-semibold text-slate-800">Deferral request</p>
                            <p class="mt-1 text-sm text-slate-500">
                                Ask a supervisor to move this due date. The stored original due date is never edited;
                                an approved deferral adds a separate revised date.
                            </p>
                        </div>
                        <span class="w-fit rounded-full px-2.5 py-0.5 text-xs font-medium {{ $deferralStyles[$deferral['state']] ?? 'bg-slate-100 text-slate-500' }}">{{ $deferralLabels[$deferral['state']] ?? ucfirst($deferral['state']) }}</span>
                    </div>

                    @if($deferral['state'] === 'deferred' && $deferral['active'])
                        <div class="mt-3 rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">
                            <span class="font-medium">Active deferral:</span>
                            original {{ $deferral['active']->original_due_at->format('M d, Y H:i') }}
                            Ã¢â€ â€™ revised {{ $deferral['active']->approved_revised_due_at->format('M d, Y H:i') }}.
                            Approved by {{ $deferral['active']->decider?->name ?? 'unknown' }}
                            at {{ $deferral['active']->decided_at?->format('M d, Y H:i') }}.
                        </div>
                    @endif

                    @if($deferral['can_request'])
                        <form method="POST" action="{{ route('pm.deferrals.store', $plan) }}" class="mt-4 space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4">
                            @csrf
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label for="revised_due_at_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">Revised due date</label>
                                    <input id="revised_due_at_{{ $plan->id }}" name="revised_due_at" type="datetime-local"
                                        value="{{ $row['suggested_revised_at']->format('Y-m-d\TH:i') }}" required
                                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                                    <p class="mt-1 text-xs text-slate-500">
                                        Must be after the original due date
                                        ({{ $plan->next_due_at?->format('M d, Y H:i') ?? 'none' }}).
                                    </p>
                                </div>
                                <div>
                                    <label for="requested_by_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">Requesting as</label>
                                    <select id="requested_by_{{ $plan->id }}" name="acting_user_id" required
                                        class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
                                        @foreach($requesters as $requester)
                                            <option value="{{ $requester->id }}">{{ $requester->name }} ({{ str_replace('_', ' ', $requester->role) }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label for="reason_{{ $plan->id }}" class="mb-1 block text-xs font-medium text-slate-600">Reason (required, at least {{ \App\Services\PmDeferralService::MIN_REASON_LENGTH }} characters)</label>
                                <textarea id="reason_{{ $plan->id }}" name="reason" rows="2" required
                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">{{ old('reason') }}</textarea>
                            </div>
                            <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-indigo-700">
                                Submit deferral request
                            </button>
                        </form>
                    @else
                        <p class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600">
                            A new request cannot be submitted now: {{ $deferral['request_block_reason'] }}
                        </p>
                    @endif

                    @if($plan->deferrals->isNotEmpty())
                        <div class="mt-4">
                            <p class="text-sm font-semibold text-slate-800">Deferral history</p>
                            <ul class="mt-2 space-y-2 text-sm text-slate-600">
                                @foreach($plan->deferrals as $history)
                                    <li class="rounded-lg border border-slate-200 p-3">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-medium text-slate-900">#{{ $history->id }}</span>
                                            <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $history->isApproved() ? 'bg-emerald-100 text-emerald-800' : ($history->isRejected() ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800') }}">
                                                {{ $history->statusLabel() }}
                                            </span>
                                            <span class="text-xs text-slate-500">
                                                requested by {{ $history->requester?->name ?? 'unknown' }}
                                                on {{ $history->requested_at->format('M d, Y H:i') }}
                                            </span>
                                        </div>
                                        <div class="mt-1">
                                            Original {{ $history->original_due_at->format('M d, Y H:i') }}
                                            Ã‚Â· requested {{ $history->requested_revised_due_at->format('M d, Y H:i') }}
                                            @if($history->isApproved() && $history->approved_revised_due_at)
                                                Ã‚Â· approved {{ $history->approved_revised_due_at->format('M d, Y H:i') }}
                                            @endif
                                        </div>
                                        <div class="mt-1">Reason: {{ $history->reason }}</div>
                                        @if($history->decided_at)
                                            <div class="mt-1 text-xs text-slate-500">
                                                {{ $history->isApproved() ? 'Approved' : 'Rejected' }}
                                                by {{ $history->decider?->name ?? 'unknown' }}
                                                at {{ $history->decided_at->format('M d, Y H:i') }}
                                                @if($history->decision_note)
                                                    Ã¢â‚¬â€ {{ $history->decision_note }}
                                                @endif
                                            </div>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>

                <div class="border-t border-slate-200 px-6 py-5">
                    <p class="text-sm font-semibold text-slate-800">Version history</p>
                    <ul class="mt-2 space-y-1 text-sm text-slate-600">
                        @foreach($plan->versions as $planVersion)
                            <li>
                                <span class="font-medium text-slate-800">v{{ $planVersion->version_number }}</span>
                                Ã‚Â· {{ $planVersion->interval_days }} days
                                Ã‚Â· effective {{ $planVersion->effective_from->format('M d, Y H:i') }}
                                @if($planVersion->notes)
                                    <span class="text-slate-500">Ã¢â‚¬â€ {{ $planVersion->notes }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </details>
        @empty
            <div class="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500 shadow-sm">
                Create a plan to record completions and interval versions.
            </div>
        @endforelse
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-2 border-b border-slate-200 bg-slate-50 px-6 py-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">Deferral approvals</h3>
                <p class="mt-1 text-sm text-slate-500">
                    Only a supervisor or administrator may decide a request, and never their own. Approval is refused
                    while the plan's asset (or any asset in its category) has a failed or expired calibration/safety record.
                </p>
            </div>
            <span class="w-fit rounded-full bg-amber-100 px-3 py-1 text-xs font-medium text-amber-800">
                {{ $deferrals->where('status', \App\Models\PmDeferral::STATUS_PENDING)->count() }} pending
            </span>
        </div>

        <div class="divide-y divide-slate-100">
            @forelse($deferrals as $deferral)
                <div class="p-6">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium text-slate-900">Deferral #{{ $deferral->id }}</span>
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-medium {{ $deferral->isApproved() ? 'bg-emerald-100 text-emerald-800' : ($deferral->isRejected() ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800') }}">
                                    {{ $deferral->statusLabel() }}
                                </span>
                            </div>
                            <p class="mt-1 text-sm text-slate-600">
                                {{ $deferral->plan?->name ?? 'Plan removed' }}
                                Ã‚Â· {{ $deferral->plan?->targetLabel() ?? 'unknown target' }}
                            </p>
                        </div>
                        <p class="text-xs text-slate-500">
                            Requested by {{ $deferral->requester?->name ?? 'unknown' }}
                            on {{ $deferral->requested_at->format('M d, Y H:i') }}
                        </p>
                    </div>

                    <div class="mt-3 grid grid-cols-1 gap-2 text-sm text-slate-700 sm:grid-cols-3">
                        <div>
                            <div class="text-xs uppercase tracking-wide text-slate-400">Original due</div>
                            <div class="font-medium">{{ $deferral->original_due_at->format('M d, Y H:i') }}</div>
                        </div>
                        <div>
                            <div class="text-xs uppercase tracking-wide text-slate-400">Requested revised</div>
                            <div class="font-medium">{{ $deferral->requested_revised_due_at->format('M d, Y H:i') }}</div>
                        </div>
                        <div>
                            <div class="text-xs uppercase tracking-wide text-slate-400">Approved revised</div>
                            <div class="font-medium">{{ $deferral->approved_revised_due_at?->format('M d, Y H:i') ?? 'Ã¢â‚¬â€' }}</div>
                        </div>
                    </div>

                    <p class="mt-3 text-sm text-slate-600"><span class="font-medium text-slate-800">Reason:</span> {{ $deferral->reason }}</p>

                    @if($deferral->decided_at)
                        <p class="mt-1 text-sm text-slate-600">
                            <span class="font-medium text-slate-800">{{ $deferral->isApproved() ? 'Approved' : 'Rejected' }}</span>
                            by {{ $deferral->decider?->name ?? 'unknown' }}
                            at {{ $deferral->decided_at->format('M d, Y H:i') }}
                            @if($deferral->decision_note)
                                Ã‚Â· {{ $deferral->decision_note }}
                            @endif
                        </p>
                    @else
                        @if(isset($blockingCalibrations[$deferral->id]))
                            <div class="mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
                                {{ $blockingCalibrations[$deferral->id] }}
                            </div>
                        @endif

                        <div class="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                            <form method="POST" action="{{ route('pm.deferrals.approve', $deferral) }}" class="space-y-2 rounded-lg border border-emerald-200 bg-emerald-50 p-4">
                                @csrf
                                <p class="text-sm font-semibold text-emerald-900">Approve deferral</p>
                                <div>
                                    <label for="approver_{{ $deferral->id }}" class="mb-1 block text-xs font-medium text-emerald-900">Deciding as</label>
                                    <select id="approver_{{ $deferral->id }}" name="acting_user_id" required class="w-full rounded-lg border border-emerald-300 px-3 py-2 text-sm">
                                        @foreach($approvers as $approver)
                                            <option value="{{ $approver->id }}" @disabled((int) $deferral->requested_by === (int) $approver->id)>
                                                {{ $approver->name }} ({{ str_replace('_', ' ', $approver->role) }}){{ (int) $deferral->requested_by === (int) $approver->id ? ' Ã¢â‚¬â€ requester' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label for="approve_note_{{ $deferral->id }}" class="mb-1 block text-xs font-medium text-emerald-900">Decision note (optional)</label>
                                    <input id="approve_note_{{ $deferral->id }}" name="note" type="text" maxlength="2000" class="w-full rounded-lg border border-emerald-300 px-3 py-2 text-sm">
                                </div>
                                <button type="submit" @disabled(isset($blockingCalibrations[$deferral->id]) || $approvers->every(fn ($approver) => (int) $deferral->requested_by === (int) $approver->id)) class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:bg-slate-300">
                                    Approve
                                </button>
                            </form>

                            <form method="POST" action="{{ route('pm.deferrals.reject', $deferral) }}" class="space-y-2 rounded-lg border border-rose-200 bg-rose-50 p-4">
                                @csrf
                                <p class="text-sm font-semibold text-rose-900">Reject deferral</p>
                                <div>
                                    <label for="rejector_{{ $deferral->id }}" class="mb-1 block text-xs font-medium text-rose-900">Deciding as</label>
                                    <select id="rejector_{{ $deferral->id }}" name="acting_user_id" required class="w-full rounded-lg border border-rose-300 px-3 py-2 text-sm">
                                        @foreach($approvers as $approver)
                                            <option value="{{ $approver->id }}" @disabled((int) $deferral->requested_by === (int) $approver->id)>
                                                {{ $approver->name }} ({{ str_replace('_', ' ', $approver->role) }}){{ (int) $deferral->requested_by === (int) $approver->id ? ' Ã¢â‚¬â€ requester' : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label for="reject_note_{{ $deferral->id }}" class="mb-1 block text-xs font-medium text-rose-900">Decision note (optional)</label>
                                    <input id="reject_note_{{ $deferral->id }}" name="note" type="text" maxlength="2000" class="w-full rounded-lg border border-rose-300 px-3 py-2 text-sm">
                                </div>
                                <button type="submit" @disabled($approvers->every(fn ($approver) => (int) $deferral->requested_by === (int) $approver->id)) class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-rose-700 disabled:cursor-not-allowed disabled:bg-slate-300">
                                    Reject
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">
                    No deferral requests yet. Submit one from a plan below to see the approval workflow.
                </div>
            @endforelse
        </div>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600 shadow-sm">
        <p class="font-medium text-slate-800">How the due engine works</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            <li><span class="font-medium">Interval versions</span> are append-only. Changing an interval creates a new version with its own effective time.</li>
            <li><span class="font-medium">Due dates</span> are last PM completion plus the interval version in effect at that completion.</li>
            <li><span class="font-medium">No rewriting:</span> adding a version leaves every stored due date untouched, so a past due date stays as it was.</li>
            <li><span class="font-medium">Overdue</span> means the stored due date is earlier than now and the plan is active.</li>
            <li><span class="font-medium">Deferrals do not rewrite</span> the stored due date. A request snapshots it, and an approved deferral stores a separate revised date with the approver and decision time.</li>
            <li><span class="font-medium">Approval is not automatic:</span> a pending request leaves the plan overdue until a supervisor or administrator decides it.</li>
            <li><span class="font-medium">Safety guard:</span> approval is refused if the plan's asset (or any asset in the category) has a failed or expired calibration/safety record.</li>
        </ul>
    </div>
</div>
@endsection


