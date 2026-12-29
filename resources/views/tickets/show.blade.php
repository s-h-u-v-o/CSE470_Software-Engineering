@extends('layouts.app')

@section('title', 'Ticket Details')
@section('header', 'Ticket #' . $ticket->id)

@php
    // $actions comes from the TicketActions service. The page only gives each action a label.
    $can = fn (string $action) => in_array($action, $actions, true);
    $steps = array_filter([
        'await_parts' => 'Wait for parts',
        'await_vendor' => 'Wait for vendor',
        'resume_work' => 'Resume work',
        'verify_pass' => 'Verify: repair passed',
        'verify_fail' => 'Verify: repair failed',
        'close' => 'Close ticket',
    ], $can, ARRAY_FILTER_USE_KEY);

    $nextStep = match ($ticket->state) {
        'reported' => 'an engineer or supervisor needs to triage it',
        'triaged' => 'an engineer needs to claim it, or a supervisor needs to assign it',
        'repaired' => 'a supervisor needs to verify the repair',
        'verified' => 'a supervisor needs to close it',
        'closed' => null,
        default => ($ticket->assignee?->name ?? 'the assigned engineer') . ' is working on it',
    };

    $minutes = fn (int $m) => $m >= 60 ? intdiv($m, 60) . 'h ' . ($m % 60) . 'm' : $m . ' min';
    $statusColour = fn (string $status) => match ($status) {
        'breached' => 'text-rose-600',
        'met', 'running' => 'text-emerald-600',
        'paused' => 'text-amber-600',
        default => 'text-slate-500',
    };
    $field = 'rounded-lg border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-teal-500 focus:ring-teal-500';
    $primary = 'bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg shadow-sm transition-colors';
    $secondary = 'bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 text-sm font-medium py-2 px-4 rounded-lg shadow-sm transition-colors';
@endphp

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6">
        <div class="flex justify-between items-start mb-6 border-b border-slate-200 pb-4">
            <div>
                <h2 class="text-2xl font-bold text-slate-800">{{ $ticket->asset->name ?? 'Unknown Asset' }}</h2>
                <p class="text-slate-500">{{ $ticket->asset->serial_number ?? '' }}</p>
            </div>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium capitalize bg-slate-100 text-slate-800">
                {{ str_replace('_', ' ', $ticket->state) }}
            </span>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
            <div>
                <h3 class="text-sm font-semibold text-slate-700 mb-2">Fault description</h3>
                <p class="text-slate-700">{{ $ticket->description }}</p>
                <p class="mt-3 text-sm font-medium {{ $blocks ? 'text-rose-600' : 'text-slate-500' }}">
                    {{ $blocks ? 'This ticket blocks use of the machine.' : 'This ticket does not block use of the machine.' }}
                </p>
            </div>
            <div>
                <h3 class="text-sm font-semibold text-slate-700 mb-2">Details</h3>
                <ul class="text-sm space-y-2 text-slate-700">
                    <li><strong>Severity:</strong> <span class="capitalize">{{ $ticket->severity ?? 'Pending triage' }}</span></li>
                    <li><strong>Reported by:</strong> {{ $ticket->reporter?->name ?? 'System' }}</li>
                    <li><strong>Assigned to:</strong> {{ $ticket->assignee?->name ?? 'Unassigned' }}</li>
                </ul>
            </div>
        </div>

        <h3 class="text-sm font-semibold text-slate-700 mb-2">SLA tracking</h3>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @foreach(['response' => 'Response (reported → assigned)', 'resolution' => 'Resolution (reported → verified)'] as $clock => $label)
                <div class="bg-slate-50 rounded-lg p-4 border border-slate-200 text-sm text-slate-600">
                    <p class="font-medium text-slate-700">{{ $label }}</p>
                    <p class="mt-1">
                        {{ $minutes($sla[$clock]['elapsed_minutes']) }}
                        @if($sla[$clock]['target_minutes'] !== null) of {{ $minutes($sla[$clock]['target_minutes']) }} @endif
                    </p>
                    <p class="mt-1 font-medium capitalize {{ $statusColour($sla[$clock]['status']) }}">
                        {{ $sla[$clock]['status'] === 'no_policy' ? 'No target until triage' : $sla[$clock]['status'] }}
                    </p>
                </div>
            @endforeach
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 space-y-6">
        <h3 class="text-lg font-semibold text-slate-800">What happens next</h3>

        @if($can('triage'))
            <form action="{{ route('tickets.triage', $ticket) }}" method="POST" class="flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-sm text-slate-600">Severity<br>
                    <select name="severity" class="{{ $field }}" required>
                        @foreach(['critical', 'major', 'minor'] as $severity)
                            <option value="{{ $severity }}" @selected($ticket->severity === $severity)>{{ ucfirst($severity) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm text-slate-600 flex-1">Note (optional)<br><input name="note" class="{{ $field }} w-full"></label>
                <button class="{{ $primary }}">Triage ticket</button>
            </form>
        @endif

        @if($can('claim'))
            <form action="{{ route('tickets.claim', $ticket) }}" method="POST">
                @csrf
                <button class="{{ $primary }}">Claim this ticket</button>
            </form>
        @endif

        @if($can('assign'))
            <form action="{{ route('tickets.assign', $ticket) }}" method="POST" class="flex flex-wrap items-end gap-3">
                @csrf
                <label class="text-sm text-slate-600">Engineer<br>
                    <select name="engineer_id" class="{{ $field }}" required>
                        @foreach($engineers as $engineer)
                            <option value="{{ $engineer->id }}">{{ $engineer->name }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="{{ $primary }}">Assign engineer</button>
            </form>
        @endif

        @if($steps)
            <form action="{{ route('tickets.transition', $ticket) }}" method="POST" class="space-y-3">
                @csrf
                <label class="block text-sm text-slate-600">
                    Note
                    @if(isset($steps['await_vendor'])) (required when waiting for parts or a vendor)
                    @elseif(isset($steps['verify_fail'])) (required when a repair failed) @endif
                    <br><input name="reason" value="{{ old('reason') }}" class="{{ $field }} w-full">
                </label>
                <div class="flex flex-wrap gap-3">
                    @foreach($steps as $action => $label)
                        <button name="action" value="{{ $action }}" class="{{ $loop->first ? $primary : $secondary }}">{{ $label }}</button>
                    @endforeach
                </div>
                @if($ticket->state === 'assigned' || $ticket->state === 'awaiting_parts')
                    <p class="text-sm text-slate-500">To order a part for this ticket, use <a href="{{ route('parts.index') }}" class="text-teal-600 hover:text-teal-800 font-medium">Spare Parts</a>.</p>
                @endif
            </form>
        @endif

        @if($can('repaired'))
            <form action="{{ route('tickets.transition', $ticket) }}" method="POST" class="space-y-3 border-t border-slate-200 pt-4">
                @csrf
                <input type="hidden" name="action" value="repaired">
                <fieldset class="space-y-2">
                    <legend class="text-sm font-semibold text-slate-700">Repair closeout checklist</legend>
                    <p class="text-sm text-slate-500">Confirm each applicable item before submitting the repair for independent supervisor verification.</p>
                    @foreach($closeoutChecks as $key => $label)
                        <label class="flex items-start gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="checklist[{{ $key }}]" value="1" required @checked(old("checklist.{$key}"))>
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </fieldset>
                <label class="block text-sm text-slate-600">Repair notes (optional)<br>
                    <input name="reason" value="{{ old('reason') }}" class="{{ $field }} w-full">
                </label>
                <button class="{{ $primary }}">Mark repaired</button>
            </form>
        @endif

        @if($can('pause_sla') || $can('resume_sla'))
            <form action="{{ route($sla['paused'] ? 'tickets.sla.resume' : 'tickets.sla.pause', $ticket) }}" method="POST" class="flex flex-wrap items-end gap-3 border-t border-slate-200 pt-4">
                @csrf
                @unless($sla['paused'])
                    <label class="text-sm text-slate-600">Why pause the SLA clock?<br>
                        <select name="reason_code" class="{{ $field }}" required>
                            @foreach($pauseReasons as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endunless
                <label class="text-sm text-slate-600 flex-1">Note (optional)<br><input name="note" class="{{ $field }} w-full"></label>
                <button class="{{ $secondary }}">{{ $sla['paused'] ? 'Resume SLA clock' : 'Pause SLA clock' }}</button>
            </form>
        @endif

        @if($can('reclassify'))
            <form action="{{ route('tickets.reclassify', $ticket) }}" method="POST" class="flex flex-wrap items-end gap-3 border-t border-slate-200 pt-4">
                @csrf
                <label class="text-sm text-slate-600">New severity<br>
                    <select name="severity" class="{{ $field }}" required>
                        @foreach(array_diff(['critical', 'major', 'minor'], [$ticket->severity]) as $severity)
                            <option value="{{ $severity }}">{{ ucfirst($severity) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-sm text-slate-600 flex-1">Reason<br><input name="reason" class="{{ $field }} w-full" required></label>
                <button class="{{ $secondary }}">Change severity</button>
            </form>
        @endif

        @if($ticket->state === 'closed')
            <p class="text-sm text-slate-600">This ticket is closed and can't be changed. Report a new ticket for a new fault.</p>
        @elseif(!$actions)
            <p class="text-sm text-slate-600">Nothing for you to do now: {{ $nextStep }}.</p>
        @endif
    </div>

    @if($ticket->repairCloseouts->isNotEmpty())
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6">
            <h3 class="text-lg font-semibold text-slate-800 mb-3">Repair closeout history</h3>
            <div class="space-y-4">
                @foreach($ticket->repairCloseouts as $closeout)
                    <section class="border-b border-slate-100 pb-4 last:border-0 last:pb-0">
                        <p class="text-sm text-slate-600">
                            Submitted by {{ $closeout->repairer?->name ?? 'Unknown user' }}
                            on {{ $closeout->submitted_at->format('Y-m-d H:i') }} UTC
                        </p>
                        <ul class="mt-2 space-y-1 text-sm text-slate-700">
                            @foreach($closeoutChecks as $key => $label)
                                <li>{{ $label }}: {{ ($closeout->checklist[$key] ?? false) ? 'Passed' : 'Not passed' }}</li>
                            @endforeach
                        </ul>
                        @if($closeout->notes)
                            <p class="mt-2 text-sm text-slate-600">Notes: {{ $closeout->notes }}</p>
                        @endif
                    </section>
                @endforeach
            </div>
        </div>
    @endif

    @if($ticket->slaPauses->isNotEmpty())
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6">
            <h3 class="text-lg font-semibold text-slate-800 mb-3">SLA pauses</h3>
            <ul class="divide-y divide-slate-100 text-sm text-slate-600">
                @foreach($ticket->slaPauses as $pause)
                    <li class="py-2">
                        {{ $pause->paused_at->format('Y-m-d H:i') }} to {{ $pause->resumed_at?->format('Y-m-d H:i') ?? 'now' }}:
                        {{ $pauseReasons[$pause->reason_code] ?? $pause->reason_code }}. Paused by {{ $pause->pausedBy?->name }}@if($pause->resumed_at), ended by {{ $pause->resumedBy?->name }}@endif.
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <h3 class="text-lg font-semibold text-slate-800 px-6 py-5 border-b border-slate-200 bg-slate-50">History</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-slate-500">
                    <tr><th class="px-6 py-3 font-medium">Time (UTC)</th><th class="px-6 py-3 font-medium">What happened</th><th class="px-6 py-3 font-medium">Who</th><th class="px-6 py-3 font-medium">Note</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-slate-700">
                    @forelse($ticket->events as $event)
                        <tr>
                            <td class="px-6 py-3 whitespace-nowrap">{{ $event->occurred_at->format('Y-m-d H:i') }}</td>
                            <td class="px-6 py-3">
                                {{ str_replace('Sla ', 'SLA ', ucfirst(str_replace('_', ' ', $event->event_type))) }}
                                @if($event->to_severity)<span class="text-slate-500">({{ $event->from_severity && $event->from_severity !== $event->to_severity ? $event->from_severity . ' → ' : '' }}{{ $event->to_severity }})</span>@endif
                            </td>
                            <td class="px-6 py-3">{{ $event->actor?->name }}</td>
                            <td class="px-6 py-3">{{ $event->event_type === 'sla_paused' ? strtr($event->reason, $pauseReasons) : $event->reason }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-6 py-4 text-slate-500">No history was recorded for this ticket.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <a href="{{ route('tickets.index') }}" class="inline-block text-teal-600 hover:text-teal-800 font-medium">&larr; Back to Tickets</a>
</div>
@endsection
