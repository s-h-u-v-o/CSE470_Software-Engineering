@extends('layouts.app')

@section('title', 'Availability Report')
@section('header', 'Availability Report')

@section('content')
@php
    $duration = function (int $minutes): string {
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return $hours > 0 ? "{$hours} h {$remaining} min" : "{$remaining} min";
    };

    $availabilityClass = function (?int $basisPoints): string {
        if ($basisPoints === null) {
            return 'text-slate-400';
        }

        if ($basisPoints >= 9900) {
            return 'text-emerald-700';
        }

        if ($basisPoints >= 9000) {
            return 'text-amber-700';
        }

        return 'text-rose-700';
    };
@endphp

<div class="space-y-6">
    <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="GET" action="{{ route('reports.availability') }}" class="flex flex-col gap-4 lg:flex-row lg:items-end">
            <div class="flex-1">
                <label for="from" class="mb-1 block text-sm font-medium text-slate-700">From</label>
                <input id="from" name="from" type="datetime-local" value="{{ $from->format('Y-m-d\TH:i') }}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>
            <div class="flex-1">
                <label for="to" class="mb-1 block text-sm font-medium text-slate-700">To</label>
                <input id="to" name="to" type="datetime-local" value="{{ $to->format('Y-m-d\TH:i') }}"
                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-1 focus:ring-teal-500">
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-teal-700">
                    Update report
                </button>
                <a href="{{ route('reports.availability') }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50">
                    Last 30 days
                </a>
            </div>
        </form>
        <p class="mt-3 text-xs text-slate-500">
            Reporting window: {{ $from->format('M d, Y H:i') }} to {{ $to->format('M d, Y H:i') }}.
            Future time is ignored. Only scheduled operating time is counted.
        </p>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-slate-500">Scheduled time</p>
            <p class="mt-2 text-2xl font-semibold text-slate-900">{{ $duration($totals['scheduled_minutes']) }}</p>
            <p class="mt-1 text-xs text-slate-400">{{ $totals['operational_assets'] }} operational asset(s)</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-slate-500">Planned downtime</p>
            <p class="mt-2 text-2xl font-semibold text-sky-700">{{ $totals['planned_minutes'] }} min</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-slate-500">Unplanned downtime</p>
            <p class="mt-2 text-2xl font-semibold text-rose-700">{{ $totals['unplanned_minutes'] }} min</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-slate-500">Service unavailable</p>
            <p class="mt-2 text-2xl font-semibold text-amber-700">{{ $totals['service_unavailable_minutes'] }} min</p>
            <p class="mt-1 text-xs text-slate-400">Equipment or staffing gap, counted once</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-slate-500">Service availability</p>
            <p class="mt-2 text-2xl font-semibold {{ $availabilityClass($totals['service_availability_bp']) }}">
                {{ $totals['service_availability'] }}
            </p>
            <p class="mt-1 text-xs text-slate-400">
                Equipment {{ $totals['equipment_availability'] }} · Staffing {{ $totals['staffing_availability'] }}
            </p>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-2 border-b border-slate-200 bg-slate-50 px-6 py-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">Availability by Asset</h3>
                <p class="mt-1 text-sm text-slate-500">
                    Availability is calculated only inside the scheduled operating calendar and the asset's operational life.
                </p>
            </div>
            <span class="w-fit rounded-full bg-slate-200 px-3 py-1 text-xs font-medium text-slate-700">
                {{ $totals['assets'] }} asset(s)
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-left">
                <thead>
                    <tr class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                        <th class="px-6 py-4 font-semibold">Asset</th>
                        <th class="px-6 py-4 font-semibold text-right">Scheduled</th>
                        <th class="px-6 py-4 font-semibold text-right">Planned</th>
                        <th class="px-6 py-4 font-semibold text-right">Unplanned</th>
                        <th class="px-6 py-4 font-semibold text-right">Equipment unavailable</th>
                        <th class="px-6 py-4 font-semibold text-right">Staffing unavailable</th>
                        <th class="px-6 py-4 font-semibold text-right">Service unavailable</th>
                        <th class="px-6 py-4 font-semibold text-right">Availability</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        <tr class="align-top transition-colors hover:bg-slate-50">
                            <td class="px-6 py-4">
                                <div class="font-medium text-slate-900">{{ $row['asset']->name }}</div>
                                <div class="text-sm text-slate-500">{{ $row['asset']->category?->name ?? 'Uncategorized' }}</div>
                                <div class="text-xs text-slate-400">SN: {{ $row['asset']->serial_number }}</div>
                                <div class="mt-1 text-xs text-slate-500">{{ $row['schedule'] }}</div>
                                @if($row['note'])
                                    <div class="mt-2 max-w-xs rounded-md bg-amber-50 px-2 py-1 text-xs text-amber-700">
                                        {{ $row['note'] }}
                                    </div>
                                @endif
                            </td>

                            @if($row['operational'])
                                <td class="px-6 py-4 text-right text-sm text-slate-700">{{ $row['scheduled_minutes'] }} min</td>
                                <td class="px-6 py-4 text-right text-sm text-sky-700">{{ $row['planned_minutes'] }} min</td>
                                <td class="px-6 py-4 text-right text-sm text-rose-700">{{ $row['unplanned_minutes'] }} min</td>
                                <td class="px-6 py-4 text-right text-sm font-medium text-slate-800">{{ $row['unavailable_minutes'] }} min</td>
                                <td class="px-6 py-4 text-right text-sm font-medium text-slate-800">{{ $row['staffing_unavailable_minutes'] }} min</td>
                                <td class="px-6 py-4 text-right text-sm font-medium text-slate-800">{{ $row['service_unavailable_minutes'] }} min</td>
                                <td class="px-6 py-4 text-right">
                                    <div class="text-sm font-semibold {{ $availabilityClass($row['service_availability_bp']) }}">
                                        {{ $row['service_availability'] }}
                                    </div>
                                    <div class="text-xs text-slate-500">Equipment {{ $row['equipment_availability'] }}</div>
                                    <div class="text-xs text-slate-500">Staffing {{ $row['staffing_availability'] }}</div>
                                </td>
                            @else
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                                <td class="px-6 py-4 text-right text-sm text-slate-400">—</td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-6 py-10 text-center text-slate-500">
                                No assets found. Receive an asset first to build an availability report.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if($rows->isNotEmpty())
                    <tfoot>
                        <tr class="border-t-2 border-slate-200 bg-slate-50 font-semibold text-slate-800">
                            <td class="px-6 py-4">
                                All assets
                                <div class="text-xs font-normal text-slate-500">{{ $totals['operational_assets'] }} with scheduled time</div>
                            </td>
                            <td class="px-6 py-4 text-right text-sm">{{ $totals['scheduled_minutes'] }} min</td>
                            <td class="px-6 py-4 text-right text-sm text-sky-700">{{ $totals['planned_minutes'] }} min</td>
                            <td class="px-6 py-4 text-right text-sm text-rose-700">{{ $totals['unplanned_minutes'] }} min</td>
                            <td class="px-6 py-4 text-right text-sm">{{ $totals['unavailable_minutes'] }} min</td>
                            <td class="px-6 py-4 text-right text-sm">{{ $totals['staffing_unavailable_minutes'] }} min</td>
                            <td class="px-6 py-4 text-right text-sm">{{ $totals['service_unavailable_minutes'] }} min</td>
                            <td class="px-6 py-4 text-right">
                                <div class="text-sm {{ $availabilityClass($totals['service_availability_bp']) }}">
                                    {{ $totals['service_availability'] }}
                                </div>
                                <div class="text-xs font-normal text-slate-500">Equipment {{ $totals['equipment_availability'] }}</div>
                                <div class="text-xs font-normal text-slate-500">Staffing {{ $totals['staffing_availability'] }}</div>
                            </td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600 shadow-sm">
        <p class="font-medium text-slate-800">How the measures are derived</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            <li><span class="font-medium">Scheduled time</span> is the part of the report window inside the configured operating calendar and after commissioning.</li>
            <li><span class="font-medium">Planned</span> and <span class="font-medium">unplanned</span> are downtime-ledger minutes clipped to scheduled time. Overlaps count once as unplanned.</li>
            <li><span class="font-medium">Equipment unavailable</span> is planned plus unplanned downtime, with overlaps removed.</li>
            <li><span class="font-medium">Staffing unavailable</span> is scheduled time without both a valid category authorization and a covering roster shift.</li>
            <li><span class="font-medium">Service unavailable</span> is the union of equipment and staffing unavailability, so overlap is never double-counted.</li>
            <li><span class="font-medium">Availability %</span> is available scheduled minutes divided by scheduled minutes, rounded down to two decimals using integer basis points.</li>
        </ul>
        <p class="mt-3 text-xs text-slate-500">
            The calendar is configured in <code class="rounded bg-slate-100 px-1 py-0.5">config/availability.php</code>
            (default: every day, 08:00–18:00). Category overrides are supported.
        </p>
    </div>
</div>
@endsection
