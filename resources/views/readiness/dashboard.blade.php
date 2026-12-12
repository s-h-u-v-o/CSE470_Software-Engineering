@extends('layouts.app')

@section('title', 'Service Readiness')
@section('header', 'Service Readiness')

@section('content')
<div class="space-y-6">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach([
            ['label' => 'Total assets', 'value' => $summary['total'], 'tone' => 'text-slate-900'],
            ['label' => 'Technically ready', 'value' => $summary['technically_ready'], 'tone' => 'text-teal-700'],
            ['label' => 'Staffing covered', 'value' => $summary['staffed'], 'tone' => 'text-blue-700'],
            ['label' => 'Service available', 'value' => $summary['service_available'], 'tone' => 'text-emerald-700'],
        ] as $card)
            <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-sm font-medium text-slate-500">{{ $card['label'] }}</p>
                <p class="mt-2 text-3xl font-semibold {{ $card['tone'] }}">{{ $card['value'] }}</p>
            </div>
        @endforeach
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-2 border-b border-slate-200 bg-slate-50 px-6 py-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">Readiness by Asset</h3>
                <p class="mt-1 text-sm text-slate-500">
                    Service availability is technical readiness AND qualified-operator coverage.
                    A staffing gap is not an equipment fault.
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
                        <th class="px-6 py-4 font-semibold">Asset</th>
                        <th class="px-6 py-4 font-semibold">Technical Readiness</th>
                        <th class="px-6 py-4 font-semibold">Staffing Readiness</th>
                        <th class="px-6 py-4 font-semibold">Service Availability</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        @php
                            $asset = $row['asset'];
                            $availability = $row['availability'];
                            $technical = $availability['technical'];
                            $staffing = $availability['staffing'];
                        @endphp
                        <tr class="align-top transition-colors hover:bg-slate-50">
                            <td class="px-6 py-4">
                                <div class="font-medium text-slate-900">{{ $asset->name }}</div>
                                <div class="text-sm text-slate-500">{{ $asset->category?->name ?? 'Uncategorized' }}</div>
                                <div class="text-xs text-slate-400">SN: {{ $asset->serial_number }}</div>
                            </td>

                            <td class="px-6 py-4">
                                @if($technical['technically_ready'])
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800">
                                        {{ $availability['technical_label'] }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800">
                                        {{ $availability['technical_label'] }}
                                    </span>
                                    @if($technical['blocker'])
                                        <div class="mt-1 max-w-xs text-xs text-amber-700">{{ $technical['blocker'] }}</div>
                                    @endif
                                @endif
                            </td>

                            <td class="px-6 py-4">
                                @if($staffing['staffed'])
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800">
                                        Qualified operator on duty
                                    </span>
                                    <div class="mt-1 text-xs text-slate-500">
                                        {{ $staffing['rostered_operators']->count() }} rostered
                                        of {{ $staffing['authorized_operators']->count() }} authorized
                                    </div>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800">
                                        {{ $staffing['label'] }}
                                    </span>
                                    @if($staffing['detail'])
                                        <div class="mt-1 max-w-xs text-xs text-slate-500">{{ $staffing['detail'] }}</div>
                                    @endif
                                @endif
                            </td>

                            <td class="px-6 py-4">
                                @if($availability['service_available'])
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800">
                                        {{ $availability['label'] }}
                                    </span>
                                @elseif($availability['blocked_by_staffing'])
                                    <span class="inline-flex items-center rounded-full bg-sky-100 px-2.5 py-0.5 text-xs font-medium text-sky-800">
                                        {{ $availability['label'] }}
                                    </span>
                                    <div class="mt-1 text-xs text-slate-500">Staffing blocker only. Equipment is technically fit.</div>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-rose-100 px-2.5 py-0.5 text-xs font-medium text-rose-800">
                                        {{ $availability['label'] }}
                                    </span>
                                    @if($availability['blocker'])
                                        <div class="mt-1 max-w-xs text-xs text-rose-700">{{ $availability['blocker'] }}</div>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-6 py-10 text-center text-slate-500">
                                No assets found. Receive an asset first to see readiness.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-600 shadow-sm">
        <p class="font-medium text-slate-800">How to read this report</p>
        <ul class="mt-2 list-disc space-y-1 pl-5">
            <li><span class="font-medium">Technical readiness</span> answers whether the machine itself is fit for use.</li>
            <li><span class="font-medium">Staffing readiness</span> requires a valid category authorization and a roster shift covering now.</li>
            <li><span class="font-medium">Service availability</span> is available only when both conditions pass. A technical block always takes precedence.</li>
        </ul>
    </div>
</div>
@endsection
