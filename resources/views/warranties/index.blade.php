@extends('layouts.app')

@section('title', 'Warranties & AMC')
@section('header', 'Warranty & AMC Tracker')

@section('content')
@php
    $today = now()->toDateString();
    $horizonDate = now()->addDays($days)->toDateString();
    $statusOf = function ($term) use ($today, $horizonDate): array {
        $end = \Illuminate\Support\Carbon::parse($term->end_date)->toDateString();
        if ($end < $today) {
            return ['Expired', 'bg-rose-100 text-rose-800'];
        }
        if ($end <= $horizonDate) {
            return ['Expiring soon', 'bg-amber-100 text-amber-800'];
        }
        return ['Active', 'bg-emerald-100 text-emerald-800'];
    };
@endphp

<div class="space-y-6">
    <!-- Summary -->
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-5 shadow-sm">
            <p class="text-sm font-medium text-amber-700">Expiring in {{ $days }} days</p>
            <p class="mt-2 text-3xl font-semibold text-amber-800">{{ $expiring->count() }}</p>
        </div>
        <div class="rounded-xl border border-sky-200 bg-sky-50 p-5 shadow-sm">
            <p class="text-sm font-medium text-sky-700">Active on uncommissioned assets</p>
            <p class="mt-2 text-3xl font-semibold text-sky-800">{{ $uncommissioned->count() }}</p>
        </div>
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-5 shadow-sm">
            <p class="text-sm font-medium text-rose-700">Expired</p>
            <p class="mt-2 text-3xl font-semibold text-rose-800">{{ $expired->count() }}</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm font-medium text-slate-500">Total records</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900">{{ $terms->count() }}</p>
        </div>
    </div>

    <!-- Filter Window -->
    <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-sm text-slate-600">
            Showing contracts expiring between <strong>{{ $today }}</strong> and <strong>{{ $horizonDate }}</strong>.
        </p>
        <form method="GET" action="{{ route('warranties.index') }}" class="flex items-center gap-2">
            <label for="days" class="text-sm font-medium text-slate-700">Alert window (days)</label>
            <input id="days" type="number" name="days" min="1" max="365" value="{{ $days }}" class="w-24 rounded-lg border border-slate-300 px-3 py-1.5 text-sm">
            <button type="submit" class="rounded-lg bg-teal-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-teal-700">Apply</button>
        </form>
    </div>

    <!-- Expiring Soon -->
    <div class="overflow-hidden rounded-xl border border-amber-200 bg-white shadow-sm">
        <div class="border-b border-amber-200 bg-amber-50 px-6 py-4">
            <h3 class="text-lg font-semibold text-amber-900">Expiring within {{ $days }} days</h3>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($expiring as $term)
                <div class="px-6 py-4 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-medium text-slate-900">
                            <a href="{{ route('assets.show', $term->asset_id) }}" class="text-teal-700 hover:underline">{{ $term->asset?->name ?? "Asset #{$term->asset_id}" }}</a>
                            <span class="ml-2 uppercase text-xs font-semibold text-slate-500">{{ $term->term_type }}</span>
                        </p>
                        <p class="text-sm text-slate-600">Provider: {{ $term->provider_name }} · Ends {{ \Illuminate\Support\Carbon::parse($term->end_date)->format('M d, Y') }}</p>
                    </div>
                    <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800">Expiring soon</span>
                </div>
            @empty
                <p class="px-6 py-6 text-sm text-slate-500">No warranties or AMCs expiring in the next {{ $days }} days.</p>
            @endforelse
        </div>
    </div>

    <!-- Active Warranty on Uncommissioned Assets -->
    <div class="overflow-hidden rounded-xl border border-sky-200 bg-white shadow-sm">
        <div class="border-b border-sky-200 bg-sky-50 px-6 py-4">
            <h3 class="text-lg font-semibold text-sky-900">Active coverage on uncommissioned assets</h3>
            <p class="mt-0.5 text-sm text-sky-700">Warranty or AMC time is running while these assets are not yet commissioned.</p>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($uncommissioned as $term)
                <div class="px-6 py-4 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-medium text-slate-900">
                            <a href="{{ route('assets.show', $term->asset_id) }}" class="text-teal-700 hover:underline">{{ $term->asset?->name ?? "Asset #{$term->asset_id}" }}</a>
                            <span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs capitalize text-slate-700">{{ str_replace('_', ' ', $term->asset?->lifecycle_state ?? 'unknown') }}</span>
                        </p>
                        <p class="text-sm text-slate-600">{{ strtoupper($term->term_type) }} · {{ $term->provider_name }} · Ends {{ \Illuminate\Support\Carbon::parse($term->end_date)->format('M d, Y') }}</p>
                    </div>
                    <span class="rounded-full bg-sky-100 px-2.5 py-0.5 text-xs font-medium text-sky-800">Coverage running</span>
                </div>
            @empty
                <p class="px-6 py-6 text-sm text-slate-500">No active warranties or AMCs are running on uncommissioned assets.</p>
            @endforelse
        </div>
    </div>

    <!-- Add Term -->
    @if($canManage)
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 class="text-lg font-semibold text-slate-800">Add Warranty / AMC Term</h3>
            <form action="{{ route('warranties.store') }}" method="POST" class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-5">
                @csrf
                <div class="md:col-span-2">
                    <label for="asset_id" class="block text-sm font-medium text-slate-700 mb-1">Asset</label>
                    <select id="asset_id" name="asset_id" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <option value="">Select asset...</option>
                        @foreach($assets as $asset)
                            <option value="{{ $asset->id }}" @selected(old('asset_id') == $asset->id)>{{ $asset->name }} ({{ $asset->serial_number }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="provider_name" class="block text-sm font-medium text-slate-700 mb-1">Provider</label>
                    <input id="provider_name" type="text" name="provider_name" value="{{ old('provider_name') }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="e.g. GE Healthcare">
                </div>
                <div>
                    <label for="term_type" class="block text-sm font-medium text-slate-700 mb-1">Type</label>
                    <select id="term_type" name="term_type" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <option value="warranty" @selected(old('term_type') === 'warranty')>Warranty</option>
                        <option value="amc" @selected(old('term_type') === 'amc')>AMC</option>
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-2 md:col-span-1">
                    <div>
                        <label for="start_date" class="block text-sm font-medium text-slate-700 mb-1">Start</label>
                        <input id="start_date" type="date" name="start_date" value="{{ old('start_date', $today) }}" required class="w-full rounded-lg border border-slate-300 px-2 py-2 text-sm">
                    </div>
                    <div>
                        <label for="end_date" class="block text-sm font-medium text-slate-700 mb-1">End</label>
                        <input id="end_date" type="date" name="end_date" value="{{ old('end_date', now()->addYear()->toDateString()) }}" required class="w-full rounded-lg border border-slate-300 px-2 py-2 text-sm">
                    </div>
                </div>
                <div class="md:col-span-5 flex justify-end">
                    <button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">Save term</button>
                </div>
            </form>
        </div>
    @endif

    <!-- All Records -->
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 bg-slate-50 px-6 py-4">
            <h3 class="text-lg font-semibold text-slate-800">All Warranty &amp; AMC Records</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-6 py-3">Asset</th>
                        <th class="px-6 py-3">Lifecycle</th>
                        <th class="px-6 py-3">Type</th>
                        <th class="px-6 py-3">Provider</th>
                        <th class="px-6 py-3">Start</th>
                        <th class="px-6 py-3">End</th>
                        <th class="px-6 py-3">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($terms as $term)
                        @php([$statusLabel, $statusClasses] = $statusOf($term))
                        <tr class="hover:bg-slate-50">
                            <td class="px-6 py-3 font-medium text-slate-900">
                                <a href="{{ route('assets.show', $term->asset_id) }}" class="text-teal-700 hover:underline">{{ $term->asset?->name ?? "Asset #{$term->asset_id}" }}</a>
                                <div class="text-xs text-slate-400">{{ $term->asset?->serial_number }}</div>
                            </td>
                            <td class="px-6 py-3 capitalize text-slate-600">{{ str_replace('_', ' ', $term->asset?->lifecycle_state ?? 'unknown') }}</td>
                            <td class="px-6 py-3 uppercase text-slate-700">{{ $term->term_type }}</td>
                            <td class="px-6 py-3 text-slate-700">{{ $term->provider_name }}</td>
                            <td class="px-6 py-3 text-slate-600">{{ \Illuminate\Support\Carbon::parse($term->start_date)->format('M d, Y') }}</td>
                            <td class="px-6 py-3 text-slate-600">{{ \Illuminate\Support\Carbon::parse($term->end_date)->format('M d, Y') }}</td>
                            <td class="px-6 py-3">
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-medium {{ $statusClasses }}">{{ $statusLabel }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-6 py-8 text-center text-slate-500">No warranty or AMC records yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
