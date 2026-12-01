@extends('layouts.app')

@section('title', 'Corrective Actions')
@section('header', 'Recurring Failures & Corrective Actions')

@section('content')
<div class="space-y-8">
    <div class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-6 shadow-sm md:flex-row md:items-center md:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-slate-900">Recurring-failure review</h2>
            <p class="mt-1 text-sm text-slate-600">G9 uses ticket occurrence dates and the configured recurrence threshold. A finding indicates a record gap, not proof of a physical fault.</p>
        </div>
        <form method="POST" action="{{ route('corrective-actions.scan') }}">
            @csrf
            <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800">Run gap scan</button>
        </form>
    </div>

    @if($errors->any())
        <div class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
            <p class="font-semibold">Please review the following:</p>
            <ul class="mt-2 list-inside list-disc">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="space-y-4">
        <h2 class="text-lg font-semibold text-slate-900">Open G9 findings</h2>
        @forelse($findings as $finding)
            <article class="rounded-xl border border-amber-200 bg-white p-6 shadow-sm">
                <p class="font-medium text-slate-900">{{ $finding->message }}</p>
                <p class="mt-2 text-sm text-slate-600">Ticket records: {{ collect($finding->records['ticket_ids'] ?? [])->map(fn ($id) => '#'.$id)->join(', ') }}</p>
                <p class="mt-2 text-sm text-slate-600">{{ $finding->next_step }}</p>
                @if($supervisors->isNotEmpty() && $engineers->isNotEmpty())
                    <form method="POST" action="{{ route('corrective-actions.store') }}" class="mt-5 grid gap-4 md:grid-cols-2">
                        @csrf
                        <input type="hidden" name="finding_id" value="{{ $finding->id }}">
                        <label class="text-sm font-medium text-slate-700">
                            Acting supervisor
                            <select name="acting_user_id" required class="mt-1 block w-full rounded-lg border-slate-300">
                                @foreach($supervisors as $supervisor)
                                    <option value="{{ $supervisor->id }}">{{ $supervisor->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="text-sm font-medium text-slate-700">
                            Assigned biomedical engineer
                            <select name="owner_id" required class="mt-1 block w-full rounded-lg border-slate-300">
                                @foreach($engineers as $engineer)
                                    <option value="{{ $engineer->id }}">{{ $engineer->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="text-sm font-medium text-slate-700 md:col-span-2">
                            Problem statement
                            <textarea name="problem_statement" required minlength="5" maxlength="5000" rows="2" class="mt-1 block w-full rounded-lg border-slate-300">{{ old('problem_statement') }}</textarea>
                        </label>
                        <label class="text-sm font-medium text-slate-700 md:col-span-2">
                            Suspected root cause (optional)
                            <textarea name="root_cause" maxlength="5000" rows="2" class="mt-1 block w-full rounded-lg border-slate-300">{{ old('root_cause') }}</textarea>
                        </label>
                        <label class="text-sm font-medium text-slate-700 md:col-span-2">
                            Planned response
                            <textarea name="planned_response" required minlength="5" maxlength="5000" rows="2" class="mt-1 block w-full rounded-lg border-slate-300">{{ old('planned_response') }}</textarea>
                        </label>
                        <div class="md:col-span-2">
                            <button type="submit" class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800">Create and assign corrective action</button>
                        </div>
                    </form>
                @else
                    <p class="mt-4 text-sm text-amber-800">Add at least one supervisor and one biomedical engineer to create an action.</p>
                @endif
            </article>
        @empty
            <p class="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-600">No open G9 findings. Run a scan to check for repeated failures.</p>
        @endforelse
    </section>

    <section class="space-y-4">
        <h2 class="text-lg font-semibold text-slate-900">Corrective-action records</h2>
        @forelse($actions as $action)
            <article class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold text-slate-900">Action #{{ $action->id }} — {{ $action->asset->name }}</h3>
                        <p class="mt-1 text-sm text-slate-600">Owner: {{ $action->owner->name }} · Created by: {{ $action->creator->name }}</p>
                    </div>
                    <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium uppercase text-slate-700">{{ str_replace('_', ' ', $action->status) }}</span>
                </div>
                <dl class="mt-4 grid gap-3 text-sm md:grid-cols-2">
                    <div><dt class="font-medium text-slate-700">Problem</dt><dd class="mt-1 text-slate-600">{{ $action->problem_statement }}</dd></div>
                    <div><dt class="font-medium text-slate-700">Planned response</dt><dd class="mt-1 text-slate-600">{{ $action->planned_response }}</dd></div>
                    @if($action->root_cause)
                        <div><dt class="font-medium text-slate-700">Root cause</dt><dd class="mt-1 text-slate-600">{{ $action->root_cause }}</dd></div>
                    @endif
                    @if($action->outcome)
                        <div><dt class="font-medium text-slate-700">Outcome</dt><dd class="mt-1 text-slate-600">{{ $action->outcome }}</dd></div>
                    @endif
                </dl>
                <p class="mt-4 text-sm text-slate-600">Linked tickets: {{ $action->tickets->map(fn ($ticket) => '#'.$ticket->id)->join(', ') }}</p>

                @if($action->status === \App\Models\CorrectiveAction::STATUS_OPEN)
                    <form method="POST" action="{{ route('corrective-actions.start', $action) }}" class="mt-4 flex flex-wrap items-end gap-3">
                        @csrf
                        <label class="text-sm font-medium text-slate-700">
                            Acting user
                            <select name="acting_user_id" required class="mt-1 block rounded-lg border-slate-300">
                                <option value="{{ $action->owner_id }}">{{ $action->owner->name }}</option>
                                @foreach($supervisors as $supervisor)
                                    <option value="{{ $supervisor->id }}">{{ $supervisor->name }} (supervisor)</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white hover:bg-blue-800">Start work</button>
                    </form>
                @elseif($action->status === \App\Models\CorrectiveAction::STATUS_IN_PROGRESS)
                    <form method="POST" action="{{ route('corrective-actions.complete', $action) }}" class="mt-4 grid gap-3 md:grid-cols-2">
                        @csrf
                        <label class="text-sm font-medium text-slate-700">
                            Acting user
                            <select name="acting_user_id" required class="mt-1 block w-full rounded-lg border-slate-300">
                                <option value="{{ $action->owner_id }}">{{ $action->owner->name }}</option>
                                @foreach($supervisors as $supervisor)
                                    <option value="{{ $supervisor->id }}">{{ $supervisor->name }} (supervisor)</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="text-sm font-medium text-slate-700">
                            Outcome (required)
                            <input name="outcome" required minlength="3" maxlength="5000" class="mt-1 block w-full rounded-lg border-slate-300">
                        </label>
                        <div class="md:col-span-2">
                            <button type="submit" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-800">Complete action</button>
                        </div>
                    </form>
                @endif
            </article>
        @empty
            <p class="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-600">No corrective actions have been recorded.</p>
        @endforelse
    </section>
</div>
@endsection
