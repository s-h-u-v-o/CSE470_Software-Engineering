@extends('layouts.app')

@section('title', 'Claims & Escalations')
@section('header', 'Claims & Escalations')

@php
    $actorSelect = function () use ($users) {
        if (auth()->check()) return '';
        $html = '<select name="acting_user_id" class="border border-slate-300 rounded-md px-2 py-1.5 text-sm" title="Acting as (development only)" required>';
        foreach ($users as $u) {
            $html .= '<option value="' . e($u->id) . '">' . e($u->name) . ' (' . e(str_replace('_', ' ', $u->role)) . ')</option>';
        }
        return $html . '</select>';
    };
@endphp

@section('content')
<div class="space-y-6 max-w-5xl mx-auto">
    @if(session('success'))
        <div class="bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-lg">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg"><strong>Rejected:</strong> {{ session('error') }}</div>
    @endif

    <section class="bg-white rounded-xl shadow-sm border border-slate-200 p-6">
        <h2 class="text-lg font-semibold text-slate-800">Claim queue</h2>
        <p class="text-sm text-slate-500 mb-4">Triaged tickets with no engineer. A claim locks the ticket; if two engineers claim at once, only one succeeds.</p>
        <div class="divide-y divide-slate-100">
            @forelse($claimable as $ticket)
                <div class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div>
                        <a href="{{ route('tickets.show', $ticket) }}" class="font-medium text-teal-700 hover:underline">#{{ $ticket->id }}</a>
                        <span class="text-slate-700">{{ $ticket->asset->name ?? 'Unknown asset' }}</span>
                        <span class="ml-2 text-xs uppercase tracking-wide text-slate-500">{{ $ticket->severity }}</span>
                        <p class="text-sm text-slate-500">{{ $ticket->description }}</p>
                    </div>
                    <form method="POST" action="{{ route('tickets.claim', $ticket) }}" class="flex items-center gap-2">
                        @csrf
                        {!! $actorSelect() !!}
                        <button class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium px-4 py-1.5 rounded-md">Claim</button>
                    </form>
                </div>
            @empty
                <p class="text-sm text-slate-500 py-2">No tickets are waiting to be claimed.</p>
            @endforelse
        </div>
    </section>

    <section class="bg-white rounded-xl shadow-sm border border-slate-200 p-6">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
            <div>
                <h2 class="text-lg font-semibold text-slate-800">SLA escalations</h2>
                <p class="text-sm text-slate-500">A breach goes to {{ implode(' → ', config('escalation.chain')) }}. Unacknowledged escalations move up after {{ config('escalation.step_minutes') }} minutes.</p>
            </div>
            <form method="POST" action="{{ route('escalations.sweep') }}" class="flex items-center gap-2">
                @csrf
                {!! $actorSelect() !!}
                <button class="bg-slate-800 hover:bg-slate-900 text-white text-sm font-medium px-4 py-1.5 rounded-md">Check for breaches now</button>
            </form>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-200">
                        <th class="py-2 pr-3">Ticket</th><th class="pr-3">Clock</th><th class="pr-3">Level</th>
                        <th class="pr-3">Sent to</th><th class="pr-3">Elapsed / target</th><th class="pr-3">Escalated (UTC)</th><th>Acknowledgement</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($escalations as $e)
                    <tr class="border-b border-slate-100 align-top">
                        <td class="py-2 pr-3"><a href="{{ route('tickets.show', $e->ticket_id) }}" class="text-teal-700 hover:underline">#{{ $e->ticket_id }}</a> {{ $e->ticket->asset->name ?? '' }}</td>
                        <td class="pr-3 capitalize">{{ $e->clock }}</td>
                        <td class="pr-3">{{ $e->level }}</td>
                        <td class="pr-3 capitalize">{{ $e->to_role }}</td>
                        <td class="pr-3 text-red-700 font-medium">{{ $e->elapsed_minutes }} / {{ $e->target_minutes }} min</td>
                        <td class="pr-3 whitespace-nowrap">{{ $e->escalated_at->format('Y-m-d H:i') }}</td>
                        <td>
                            @if($e->acknowledged_at)
                                {{ $e->acknowledger?->name }}, {{ $e->acknowledged_at->format('Y-m-d H:i') }}
                                @if($e->acknowledgement_note)<span class="text-slate-500">: {{ $e->acknowledgement_note }}</span>@endif
                            @else
                                <form method="POST" action="{{ route('escalations.acknowledge', $e) }}" class="flex flex-wrap items-center gap-2">
                                    @csrf
                                    <input name="note" class="border border-slate-300 rounded-md px-2 py-1.5 text-sm" placeholder="Note (optional)">
                                    {!! $actorSelect() !!}
                                    <button class="bg-amber-600 hover:bg-amber-700 text-white text-sm font-medium px-3 py-1.5 rounded-md">Acknowledge</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-4 text-slate-500">No escalations recorded.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
