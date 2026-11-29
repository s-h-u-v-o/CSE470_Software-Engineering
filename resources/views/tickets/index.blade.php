@extends('layouts.app')

@section('title', 'Maintenance Tickets')
@section('header', 'Maintenance Tickets')

@section('content')
<div class="space-y-6">
    <!-- Report Fault Form -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden" x-data="{ open: false }">
        <button @click="open = !open" class="w-full px-6 py-4 bg-slate-50 border-b border-slate-200 flex justify-between items-center focus:outline-none">
            <h3 class="text-lg font-semibold text-slate-800">Report a New Fault</h3>
            <svg class="w-5 h-5 text-slate-500 transform transition-transform" :class="{'rotate-180': open}" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
        </button>
        
        <div x-show="open" x-cloak class="p-6">
            <form action="{{ route('tickets.store') }}" method="POST" class="space-y-4">
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Asset</label>
                        <select name="asset_id" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                            <option value="">Select an asset...</option>
                            @foreach($assets as $asset)
                                <option value="{{ $asset->id }}">{{ $asset->name }} ({{ $asset->serial_number }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Severity</label>
                        <select name="severity" class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                            <option value="">Unknown (Triage later)</option>
                            <option value="critical">Critical (Blocks readiness now)</option>
                            <option value="major">Major</option>
                            <option value="minor">Minor</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1">Description</label>
                    <textarea name="description" rows="3" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500" placeholder="Describe the fault..."></textarea>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white font-medium py-2 px-5 rounded-lg shadow-sm transition-colors">Report Ticket</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Ticket List -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Active Tickets</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wider">
                        <th class="px-6 py-4 font-semibold">ID</th>
                        <th class="px-6 py-4 font-semibold">Asset</th>
                        <th class="px-6 py-4 font-semibold">State</th>
                        <th class="px-6 py-4 font-semibold">Severity</th>
                        <th class="px-6 py-4 font-semibold">Assignee</th>
                        <th class="px-6 py-4 font-semibold">SLA Status</th>
                        <th class="px-6 py-4 font-semibold text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($tickets as $ticket)
                    <tr class="hover:bg-slate-50 transition-colors">
                        <td class="px-6 py-4 font-medium text-slate-500">#{{ $ticket->id }}</td>
                        <td class="px-6 py-4 font-medium text-slate-900">{{ $ticket->asset->name ?? 'Unknown Asset' }}</td>
                        <td class="px-6 py-4">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium capitalize bg-slate-100 text-slate-800">
                                {{ str_replace('_', ' ', $ticket->state) }}
                            </span>
                        </td>
                        <td class="px-6 py-4">
                            @if($ticket->severity)
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium capitalize
                                    @if($ticket->severity === 'critical') bg-rose-100 text-rose-800
                                    @elseif($ticket->severity === 'major') bg-amber-100 text-amber-800
                                    @else bg-blue-100 text-blue-800 @endif">
                                    {{ $ticket->severity }}
                                </span>
                            @else
                                <span class="text-slate-400">—</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-slate-600">
                            {{ $ticket->assignedTo?->name ?? 'Unassigned' }}
                        </td>
                        
                        <!-- BULLETPROOF SLA COLUMN -->
                        <td class="px-6 py-4">
                            @php
                                $resolution = data_get($sla, "{$ticket->id}.resolution");
                            @endphp
                            
                            @if($resolution && isset($resolution['status']))
                                <div class="flex flex-col">
                                    <span class="text-sm font-medium {{ $resolution['status'] === 'breached' ? 'text-rose-600' : 'text-emerald-600' }}">
                                        {{ str_replace('_', ' ', $resolution['status']) }}
                                    </span>
                                    <span class="text-xs text-slate-500">
                                        {{ $resolution['elapsed_minutes'] ?? 0 }}{{ isset($resolution['target_minutes']) ? ' / ' . $resolution['target_minutes'] : '' }} min
                                    </span>
                                </div>
                            @else
                                <span class="text-sm text-slate-400">—</span>
                            @endif
                        </td>

                        <td class="px-6 py-4 text-right">
                            <a href="{{ route('tickets.show', $ticket) }}" class="text-sm font-medium text-teal-600 hover:text-teal-800 bg-teal-50 px-3 py-1.5 rounded-md transition-colors">View</a>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="7" class="px-6 py-10 text-center text-slate-500">No active tickets.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection