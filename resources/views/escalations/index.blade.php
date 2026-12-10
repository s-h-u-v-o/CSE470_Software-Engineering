<!-- resources/views/escalations/index.blade.php -->
@extends('layouts.app')

@section('title', 'Claims & Escalations')
@section('header', 'Claims & Escalations')

@php
    $actorSelect = function () use ($users) {
        if (auth()->check()) return '';
        $html = '<select name="acting_user_id" class="rounded-lg border-slate-300 text-sm">';
        foreach ($users as $u) {
            $html .= '<option value="' . $u->id . '">' . e($u->name) . ' (' . e(str_replace('_', ' ', $u->role)) . ')</option>';
        }
        return $html . '</select>';
    };
@endphp

@section('content')
<div class="space-y-8">
    <!-- Claim Queue -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Claim queue</h3>
            <p class="text-sm text-slate-500 mt-1">Triaged tickets with no engineer. A claim locks the ticket; if two engineers claim at once, only one succeeds.</p>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($claimable as $ticket)
                <div class="p-6 flex justify-between items-center">
                    <div>
                        <p class="font-medium text-slate-800">Ticket #{{ $ticket->id }} — {{ $ticket->asset->name ?? 'Unknown Asset' }}</p>
                        <p class="text-sm text-slate-500 mt-1">{{ $ticket->description }}</p>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium mt-2
                            @if($ticket->severity === 'critical') bg-rose-100 text-rose-800
                            @elseif($ticket->severity === 'major') bg-amber-100 text-amber-800
                            @else bg-blue-100 text-blue-800 @endif">
                            {{ ucfirst($ticket->severity) }}
                        </span>
                    </div>
                    <form action="{{ route('tickets.claim', $ticket) }}" method="POST" class="flex items-center space-x-2">
                        @csrf
                        {!! $actorSelect() !!}
                        <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm">Claim</button>
                    </form>
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">No tickets are waiting to be claimed.</div>
            @endforelse
        </div>
    </div>

    <!-- SLA Escalations -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">SLA Escalations</h3>
                <p class="text-sm text-slate-500 mt-1">A breach goes to {{ implode(' → ', config('escalation.chain')) }}. Unacknowledged escalations move up after {{ config('escalation.step_minutes') }} minutes.</p>
            </div>
            <form action="{{ route('escalations.sweep') }}" method="POST">
                @csrf
                {!! $actorSelect() !!}
                <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm">Check for Breaches</button>
            </form>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wider">
                        <th class="px-6 py-4 font-semibold">Ticket</th>
                        <th class="px-6 py-4 font-semibold">Clock</th>
                        <th class="px-6 py-4 font-semibold">Level</th>
                        <th class="px-6 py-4 font-semibold">Sent To</th>
                        <th class="px-6 py-4 font-semibold">Elapsed / Target</th>
                        <th class="px-6 py-4 font-semibold">Escalated (UTC)</th>
                        <th class="px-6 py-4 font-semibold">Acknowledgement</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($escalations as $e)
                    <tr class="hover:bg-slate-50">
                        <td class="px-6 py-4 font-medium text-slate-800">#{{ $e->ticket_id }} ({{ $e->ticket->asset->name ?? '' }})</td>
                        <td class="px-6 py-4 text-sm text-slate-600 capitalize">{{ $e->clock }}</td>
                        <td class="px-6 py-4 text-sm text-slate-600">{{ $e->level }}</td>
                        <td class="px-6 py-4 text-sm text-slate-600 capitalize">{{ str_replace('_', ' ', $e->to_role) }}</td>
                        <td class="px-6 py-4 text-sm text-slate-600">{{ $e->elapsed_minutes }} / {{ $e->target_minutes }} min</td>
                        <td class="px-6 py-4 text-sm text-slate-600">{{ $e->escalated_at->format('Y-m-d H:i') }}</td>
                        <td class="px-6 py-4 text-sm">
                            @if($e->acknowledged_at)
                                <span class="text-emerald-600">{{ $e->acknowledger?->name }}, {{ $e->acknowledged_at->format('Y-m-d H:i') }}</span>
                                @if($e->acknowledgement_note) <span class="text-slate-500">: {{ $e->acknowledgement_note }}</span> @endif
                            @else
                                <form action="{{ route('escalations.acknowledge', $e) }}" method="POST" class="flex items-center space-x-2">
                                    @csrf
                                    {!! $actorSelect() !!}
                                    <button type="submit" class="text-teal-600 hover:text-teal-800 font-medium">Acknowledge</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="7" class="px-6 py-10 text-center text-slate-500">No escalations recorded.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection