<!-- resources/views/corrective-actions/index.blade.php -->
@extends('layouts.app')

@section('title', 'Corrective Actions')
@section('header', 'Recurring Failures & Corrective Actions')

@section('content')
<div class="space-y-8">
    <!-- G9 Findings Section -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
            <div>
                <h3 class="text-lg font-semibold text-slate-800">Open G9 findings</h3>
                <p class="text-sm text-slate-500 mt-1">G9 flags repeated failures. A finding indicates a record gap, not proof of a physical fault.</p>
            </div>
            <form action="{{ route('corrective-actions.scan') }}" method="POST">
                @csrf
                <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm">Run Gap Scan</button>
            </form>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($findings as $finding)
                <div class="p-6">
                    <p class="text-slate-800 font-medium">{{ $finding->message }}</p>
                    <p class="text-sm text-slate-500 mt-1">Tickets: {{ collect($finding->records['ticket_ids'] ?? [])->map(fn($id) => '#'.$id)->join(', ') }}</p>
                    <p class="text-sm text-slate-500 mt-1">{{ $finding->next_step }}</p>

                    @if($supervisors->isNotEmpty() && $engineers->isNotEmpty())
                        <form action="{{ route('corrective-actions.store') }}" method="POST" class="mt-4 bg-slate-50 p-4 rounded-lg border border-slate-200">
                            @csrf
                            <input type="hidden" name="finding_id" value="{{ $finding->id }}">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 mb-1">Acting Supervisor</label>
                                    <select name="acting_user_id" required class="w-full rounded-lg border-slate-300 shadow-sm">
                                        @foreach($supervisors as $sup)
                                            <option value="{{ $sup->id }}">{{ $sup->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-slate-700 mb-1">Assign Engineer</label>
                                    <select name="owner_id" required class="w-full rounded-lg border-slate-300 shadow-sm">
                                        @foreach($engineers as $eng)
                                            <option value="{{ $eng->id }}">{{ $eng->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-slate-700 mb-1">Problem Statement</label>
                                    <input type="text" name="problem_statement" required class="w-full rounded-lg border-slate-300 shadow-sm" value="{{ old('problem_statement') }}">
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-slate-700 mb-1">Suspected Root Cause (Optional)</label>
                                    <input type="text" name="root_cause" class="w-full rounded-lg border-slate-300 shadow-sm" value="{{ old('root_cause') }}">
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-slate-700 mb-1">Planned Response</label>
                                    <input type="text" name="planned_response" required class="w-full rounded-lg border-slate-300 shadow-sm" value="{{ old('planned_response') }}">
                                </div>
                            </div>
                            <div class="mt-4 flex justify-end">
                                <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg">Create and assign corrective action</button>
                            </div>
                        </form>
                    @else
                        <p class="text-sm text-rose-600 mt-2">Add at least one supervisor and one engineer to create an action.</p>
                    @endif
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">No open G9 findings. Run a scan to check for repeated failures.</div>
            @endforelse
        </div>
    </div>

    <!-- Existing Corrective Actions -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">Corrective Action Records</h3>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($actions as $action)
                <div class="p-6">
                    <div class="flex justify-between items-start">
                        <div>
                            <h4 class="text-lg font-semibold text-slate-800">Action #{{ $action->id }} — {{ $action->asset->name }}</h4>
                            <p class="text-sm text-slate-500">Owner: {{ $action->owner->name }} · Created by: {{ $action->creator->name }}</p>
                        </div>
                        <span class="px-3 py-1 rounded-full text-xs font-medium capitalize {{ $action->status === 'open' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800' }}">{{ str_replace('_', ' ', $action->status) }}</span>
                    </div>
                    <div class="mt-4 grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                        <div><span class="font-medium text-slate-700">Problem:</span> {{ $action->problem_statement }}</div>
                        <div><span class="font-medium text-slate-700">Planned Response:</span> {{ $action->planned_response }}</div>
                        @if($action->root_cause)<div><span class="font-medium text-slate-700">Root Cause:</span> {{ $action->root_cause }}</div>@endif
                        @if($action->outcome)<div><span class="font-medium text-slate-700">Outcome:</span> {{ $action->outcome }}</div>@endif
                        <div class="md:col-span-2"><span class="font-medium text-slate-700">Linked Tickets:</span> {{ $action->tickets->map(fn($t) => '#'.$t->id)->join(', ') }}</div>
                    </div>
                    <div class="mt-4 pt-4 border-t border-slate-100 flex space-x-4">
                        @if($action->status === \App\Models\CorrectiveAction::STATUS_OPEN)
                            <form action="{{ route('corrective-actions.start', $action) }}" method="POST" class="flex items-center space-x-2">
                                @csrf
                                <select name="acting_user_id" class="rounded-lg border-slate-300 text-sm">
                                    @foreach($supervisors as $sup)<option value="{{ $sup->id }}">{{ $sup->name }} (Supervisor)</option>@endforeach
                                </select>
                                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Start Work</button>
                            </form>
                        @elseif($action->status === \App\Models\CorrectiveAction::STATUS_IN_PROGRESS)
                            <form action="{{ route('corrective-actions.complete', $action) }}" method="POST" class="flex items-center space-x-2 w-full">
                                @csrf
                                <select name="acting_user_id" class="rounded-lg border-slate-300 text-sm">
                                    @foreach($supervisors as $sup)<option value="{{ $sup->id }}">{{ $sup->name }} (Supervisor)</option>@endforeach
                                </select>
                                <input type="text" name="outcome" required placeholder="Outcome (required)" class="flex-1 rounded-lg border-slate-300 text-sm">
                                <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium py-1.5 px-3 rounded-lg">Complete</button>
                            </form>
                        @endif
                    </div>
                </div>
            @empty
                <div class="p-6 text-center text-slate-500">No corrective actions have been recorded.</div>
            @endforelse
        </div>
    </div>
</div>
@endsection