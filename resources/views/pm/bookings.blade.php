@extends('layouts.app')

@section('title', 'PM Slot Booking')
@section('header', 'PM Slot Booking')

@php
    $input = 'rounded-lg border border-slate-300 text-sm px-2 py-1.5';
    $planLabel = fn ($plan) => $plan ? "#{$plan->id} {$plan->name} — {$plan->targetLabel()}" : 'Deleted plan';
@endphp

@section('content')
<div class="space-y-8">
    @include('partials.flash')

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Book a PM slot</h3>
            <p class="text-sm text-slate-500 mt-1">
                The slot length comes from the plan's duration. A booking is accepted only if the engineer is authorized for the
                equipment category, rostered for the whole slot, inside the maintenance window, and not already booked.
                Each plan can have one open booking.
            </p>
        </div>
        <form action="{{ route('pm.bookings.store') }}" method="POST" class="p-6 flex flex-wrap items-end gap-3">
            @csrf
            <label class="text-sm text-slate-600">PM plan<br>
                <select name="pm_plan_id" class="{{ $input }}" required>
                    @foreach($plans as $plan)
                        <option value="{{ $plan->id }}" @selected(old('pm_plan_id') == $plan->id)>{{ $planLabel($plan) }} ({{ $plan->duration_minutes }} min, due {{ $plan->next_due_at?->format('Y-m-d') ?? '—' }})</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm text-slate-600">Engineer<br>
                <select name="engineer_id" class="{{ $input }}" required>
                    @foreach($engineers as $e)
                        <option value="{{ $e->id }}" @selected(old('engineer_id') == $e->id)>{{ $e->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm text-slate-600">Start (UTC)<br>
                <input type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" class="{{ $input }}" required>
            </label>
            @include('partials.acting-user')
            <button class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm">Book</button>
        </form>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Open bookings</h3>
            <p class="text-sm text-slate-500 mt-1">Rescheduling checks every rule again. The old booking is kept in the history.</p>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($open as $b)
                <div class="p-6 space-y-3">
                    <div class="flex flex-wrap justify-between gap-2">
                        <div>
                            <p class="font-medium text-slate-800">Booking #{{ $b->id }} · {{ $planLabel($b->plan) }}</p>
                            <p class="text-sm text-slate-500">{{ $b->engineer?->name }} · {{ $b->starts_at->format('D Y-m-d H:i') }}–{{ $b->ends_at->format('H:i') }} UTC
                                @if($b->rescheduled_from_id) · moved from #{{ $b->rescheduled_from_id }} @endif</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-6">
                        <form action="{{ route('pm.bookings.reschedule', $b) }}" method="POST" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input type="datetime-local" name="starts_at" value="{{ $b->starts_at->format('Y-m-d\TH:i') }}" class="{{ $input }}" required>
                            <select name="engineer_id" class="{{ $input }}">
                                <option value="">Same engineer</option>
                                @foreach($engineers as $e)
                                    @if($e->id !== $b->engineer_id)<option value="{{ $e->id }}">{{ $e->name }}</option>@endif
                                @endforeach
                            </select>
                            <input name="reason" class="{{ $input }}" placeholder="Reason" required>
                            @include('partials.acting-user')
                            <button class="bg-slate-800 hover:bg-slate-900 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Reschedule</button>
                        </form>
                        <form action="{{ route('pm.bookings.cancel', $b) }}" method="POST" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input name="reason" class="{{ $input }}" placeholder="Reason" required>
                            @include('partials.acting-user')
                            <button class="bg-rose-600 hover:bg-rose-700 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Cancel</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">No open bookings.</div>
            @endforelse
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">History</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500 border-b border-slate-200">
                    <tr><th class="px-6 py-2">#</th><th class="pr-4">Plan</th><th class="pr-4">Engineer</th><th class="pr-4">Slot (UTC)</th><th class="pr-4">Status</th><th class="pr-6">Reason</th></tr>
                </thead>
                <tbody>
                @forelse($history as $b)
                    <tr class="border-b border-slate-100">
                        <td class="px-6 py-2">{{ $b->id }}</td>
                        <td class="pr-4">{{ $planLabel($b->plan) }}</td>
                        <td class="pr-4">{{ $b->engineer?->name }}</td>
                        <td class="pr-4 whitespace-nowrap">{{ $b->starts_at->format('Y-m-d H:i') }}–{{ $b->ends_at->format('H:i') }}</td>
                        <td class="pr-4 capitalize">{{ $b->displayStatus() }}</td>
                        <td class="pr-6 text-slate-500">{{ $b->close_reason }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-6 py-4 text-slate-500">Nothing yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
