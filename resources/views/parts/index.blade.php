@extends('layouts.app')

@section('title', 'Spare Parts')
@section('header', 'Spare-Parts Requisitions')

@php $input = 'rounded-lg border border-slate-300 text-sm px-2 py-1.5'; @endphp

@section('content')
<div class="space-y-8">
    @include('partials.flash')

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Request a part</h3>
            <p class="text-sm text-slate-500 mt-1">The ticket moves to <em>awaiting parts</em>. When every part on it is received or cancelled, the ticket goes back to the engineer.</p>
        </div>
        <form action="{{ route('parts.store') }}" method="POST" class="p-6 flex flex-wrap items-end gap-3">
            @csrf
            <label class="text-sm text-slate-600">Ticket<br>
                <select name="ticket_id" class="{{ $input }}" required>
                    @forelse($tickets as $t)
                        <option value="{{ $t->id }}" @selected(old('ticket_id') == $t->id)>#{{ $t->id }} {{ $t->asset->name ?? '' }} ({{ str_replace('_', ' ', $t->state) }}, {{ $t->assignee?->name ?? 'unassigned' }})</option>
                    @empty
                        <option value="" disabled selected>No assigned tickets</option>
                    @endforelse
                </select>
            </label>
            <label class="text-sm text-slate-600">Part<br><input name="part_name" value="{{ old('part_name') }}" class="{{ $input }}" required></label>
            <label class="text-sm text-slate-600">Part no.<br><input name="part_number" value="{{ old('part_number') }}" class="{{ $input }} w-28"></label>
            <label class="text-sm text-slate-600">Qty<br><input type="number" min="1" name="quantity" value="{{ old('quantity', 1) }}" class="{{ $input }} w-20" required></label>
            <label class="text-sm text-slate-600 flex-1 min-w-48">Reason<br><input name="reason" value="{{ old('reason') }}" class="{{ $input }} w-full" required></label>
            @include('partials.acting-user')
            <button class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm">Request</button>
        </form>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50"><h3 class="text-lg font-semibold text-slate-800">Open requisitions</h3></div>
        <div class="divide-y divide-slate-100">
            @forelse($open as $r)
                <div class="p-6 flex flex-wrap justify-between gap-4">
                    <div>
                        <p class="font-medium text-slate-800">#{{ $r->id }} · {{ $r->quantity }} × {{ $r->part_name }} @if($r->part_number)<span class="text-slate-500">({{ $r->part_number }})</span>@endif</p>
                        <p class="text-sm text-slate-500">Ticket <a class="text-teal-700 hover:underline" href="{{ route('tickets.show', $r->ticket_id) }}">#{{ $r->ticket_id }}</a> {{ $r->ticket->asset->name ?? '' }} · requested by {{ $r->requester?->name }} {{ $r->requested_at->format('Y-m-d H:i') }} UTC</p>
                        <p class="text-sm text-slate-600 mt-1">{{ $r->reason }}</p>
                    </div>
                    <div class="flex flex-col gap-2">
                        <form action="{{ route('parts.receive', $r) }}" method="POST" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input name="note" class="{{ $input }}" placeholder="Receipt note">
                            @include('partials.acting-user')
                            <button class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Received</button>
                        </form>
                        <form action="{{ route('parts.cancel', $r) }}" method="POST" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input name="reason" class="{{ $input }}" placeholder="Why not needed" required>
                            @include('partials.acting-user')
                            <button class="bg-rose-600 hover:bg-rose-700 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Cancel</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">No parts are on order.</div>
            @endforelse
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50"><h3 class="text-lg font-semibold text-slate-800">Recently closed</h3></div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500 border-b border-slate-200">
                    <tr><th class="px-6 py-2">#</th><th class="pr-4">Ticket</th><th class="pr-4">Part</th><th class="pr-4">Status</th><th class="pr-4">By</th><th class="pr-4">When (UTC)</th><th class="pr-6">Note</th></tr>
                </thead>
                <tbody>
                @forelse($closed as $r)
                    <tr class="border-b border-slate-100">
                        <td class="px-6 py-2">{{ $r->id }}</td>
                        <td class="pr-4">#{{ $r->ticket_id }}</td>
                        <td class="pr-4">{{ $r->quantity }} × {{ $r->part_name }}</td>
                        <td class="pr-4 capitalize">{{ $r->status }}</td>
                        <td class="pr-4">{{ $r->closer?->name }}</td>
                        <td class="pr-4 whitespace-nowrap">{{ $r->closed_at?->format('Y-m-d H:i') }}</td>
                        <td class="pr-6 text-slate-500">{{ $r->close_note }}</td>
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
