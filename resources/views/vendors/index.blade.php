@extends('layouts.app')

@section('title', 'Vendors')
@section('header', 'Vendor Service Log & Scorecard')

@php
    $input = 'rounded-lg border border-slate-300 text-sm px-2 py-1.5';
    $mins = fn ($m) => $m === null ? '—' : ($m >= 60 ? intdiv($m, 60) . 'h ' . ($m % 60) . 'm' : $m . 'm');
@endphp

@section('content')
<div class="space-y-8">
    @include('partials.flash')

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Scorecard</h3>
            <p class="text-sm text-slate-500 mt-1">
                Computed only from the visits logged below. Response = called → arrived; resolution = called → resolved (whole minutes).
                Rates and ranks need at least {{ $scorecard['min_sample'] }} finished visits, and a rank needs two vendors that qualify.
            </p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500 border-b border-slate-200">
                    <tr><th class="px-6 py-2">Vendor</th><th class="pr-4">Calls</th><th class="pr-4">Open</th><th class="pr-4">Resolved / finished</th>
                        <th class="pr-4">Median response</th><th class="pr-4">Worst response</th><th class="pr-4">Median resolution</th><th class="pr-4">Resolution rate</th><th class="pr-6">Rank</th></tr>
                </thead>
                <tbody>
                @forelse($scorecard['rows'] as $row)
                    <tr class="border-b border-slate-100">
                        <td class="px-6 py-2 font-medium text-slate-800">{{ $row['vendor']->name }} @unless($row['vendor']->is_active)<span class="text-xs text-slate-400">(inactive)</span>@endunless</td>
                        <td class="pr-4">{{ $row['calls'] }}</td>
                        <td class="pr-4">{{ $row['open'] }}</td>
                        <td class="pr-4">{{ $row['resolved'] }} / {{ $row['finished'] }}</td>
                        <td class="pr-4">{{ $mins($row['median_response_minutes']) }}</td>
                        <td class="pr-4">{{ $mins($row['max_response_minutes']) }}</td>
                        <td class="pr-4">{{ $mins($row['median_resolution_minutes']) }}</td>
                        <td class="pr-4">
                            @if($row['sample_sufficient']) {{ $row['resolution_rate_percent'] }}%
                            @else <span class="text-amber-700">Insufficient data ({{ $row['finished'] }} of {{ $scorecard['min_sample'] }})</span> @endif
                        </td>
                        <td class="pr-6">{{ $row['rank'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="px-6 py-4 text-slate-500">No vendors yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="grid gap-8 lg:grid-cols-2">
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="px-6 py-5 border-b border-slate-200 bg-slate-50"><h3 class="text-lg font-semibold text-slate-800">Log a vendor call</h3></div>
            <form action="{{ route('vendors.visits.store') }}" method="POST" class="p-6 flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-sm text-slate-600">Vendor<br>
                    <select name="vendor_id" class="{{ $input }}" required>
                        @foreach($vendors as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach
                    </select>
                </label>
                <label class="text-sm text-slate-600">Ticket (optional)<br>
                    <select name="ticket_id" class="{{ $input }}">
                        <option value="">None</option>
                        @foreach($tickets as $t)<option value="{{ $t->id }}">#{{ $t->id }} {{ $t->asset->name ?? '' }} ({{ str_replace('_', ' ', $t->state) }})</option>@endforeach
                    </select>
                </label>
                <label class="text-sm text-slate-600">Called at (UTC)<br><input type="datetime-local" name="called_at" class="{{ $input }}" required></label>
                <label class="text-sm text-slate-600 flex-1 min-w-40">Notes<br><input name="notes" class="{{ $input }} w-full"></label>
                @include('partials.acting-user')
                <button class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm">Log call</button>
            </form>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="px-6 py-5 border-b border-slate-200 bg-slate-50"><h3 class="text-lg font-semibold text-slate-800">Add a vendor</h3></div>
            <form action="{{ route('vendors.store') }}" method="POST" class="p-6 flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-sm text-slate-600">Name<br><input name="name" class="{{ $input }}" required></label>
                <label class="text-sm text-slate-600">Contact<br><input name="contact" class="{{ $input }}"></label>
                @include('partials.acting-user')
                <button class="bg-slate-800 hover:bg-slate-900 text-white text-sm font-medium py-2 px-4 rounded-lg">Add vendor</button>
            </form>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50"><h3 class="text-lg font-semibold text-slate-800">Open visits</h3></div>
        <div class="divide-y divide-slate-100">
            @forelse($openVisits as $visit)
                <div class="p-6 flex flex-wrap justify-between gap-4">
                    <div>
                        <p class="font-medium text-slate-800">Visit #{{ $visit->id }} · {{ $visit->vendor->name }}
                            @if($visit->ticket_id) · ticket <a class="text-teal-700 hover:underline" href="{{ route('tickets.show', $visit->ticket_id) }}">#{{ $visit->ticket_id }}</a> @endif</p>
                        <p class="text-sm text-slate-500">Called {{ $visit->called_at->format('Y-m-d H:i') }} UTC
                            @if($visit->arrived_at) · arrived {{ $visit->arrived_at->format('Y-m-d H:i') }} ({{ $mins($visit->responseMinutes()) }}) @if($visit->technician) · {{ $visit->technician }} @endif @endif</p>
                    </div>
                    @if(!$visit->arrived_at)
                        <form action="{{ route('vendors.visits.arrival', $visit) }}" method="POST" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input type="datetime-local" name="arrived_at" class="{{ $input }}" required>
                            <input name="technician" class="{{ $input }}" placeholder="Technician">
                            @include('partials.acting-user')
                            <button class="bg-slate-800 hover:bg-slate-900 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Record arrival</button>
                        </form>
                    @else
                        <form action="{{ route('vendors.visits.outcome', $visit) }}" method="POST" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <select name="outcome" class="{{ $input }}"><option value="resolved">Resolved</option><option value="not_resolved">Not resolved</option></select>
                            <input type="datetime-local" name="closed_at" class="{{ $input }}" required>
                            <input name="notes" class="{{ $input }}" placeholder="Notes">
                            @include('partials.acting-user')
                            <button class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Record outcome</button>
                        </form>
                    @endif
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">No open vendor visits.</div>
            @endforelse
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50"><h3 class="text-lg font-semibold text-slate-800">Recent finished visits</h3></div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500 border-b border-slate-200">
                    <tr><th class="px-6 py-2">#</th><th class="pr-4">Vendor</th><th class="pr-4">Ticket</th><th class="pr-4">Called (UTC)</th><th class="pr-4">Response</th><th class="pr-4">Outcome</th><th class="pr-6">Resolution</th></tr>
                </thead>
                <tbody>
                @forelse($recentVisits as $visit)
                    <tr class="border-b border-slate-100">
                        <td class="px-6 py-2">{{ $visit->id }}</td>
                        <td class="pr-4">{{ $visit->vendor->name }}</td>
                        <td class="pr-4">{{ $visit->ticket_id ? '#' . $visit->ticket_id : '—' }}</td>
                        <td class="pr-4 whitespace-nowrap">{{ $visit->called_at->format('Y-m-d H:i') }}</td>
                        <td class="pr-4">{{ $mins($visit->responseMinutes()) }}</td>
                        <td class="pr-4">{{ str_replace('_', ' ', $visit->outcome) }}</td>
                        <td class="pr-6">{{ $mins($visit->resolutionMinutes()) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-6 py-4 text-slate-500">Nothing yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
