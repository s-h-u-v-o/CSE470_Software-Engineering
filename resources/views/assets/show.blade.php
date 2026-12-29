<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Checklist - {{ $asset->name }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>[x-cloak] { display: none !important; }</style>
</head>
<body class="bg-gray-100 p-8">
    <div class="max-w-2xl mx-auto">
        <a href="{{ route('assets.index') }}" class="text-blue-500 hover:underline mb-4 inline-block">&larr; Back to Dashboard</a>
        
        <h1 class="text-2xl font-bold mb-2">Commissioning Checklist</h1>
        <p class="text-gray-600 mb-6">Asset: <strong>{{ $asset->name }}</strong> ({{ $asset->serial_number }})</p>

        @if(session('success'))
            <div class="bg-green-100 text-green-700 p-3 rounded mb-4">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="bg-red-100 text-red-700 p-3 rounded mb-4">{{ session('error') }}</div>
        @endif
        <section class="bg-white shadow rounded p-4 mb-6">
            <h2 class="text-lg font-bold">Derived technical readiness</h2>
            <p class="mt-2 font-semibold {{ $readiness['technically_ready'] ? 'text-green-700' : 'text-red-700' }}">
                {{ str_replace('_', ' ', $readiness['state']) }}
            </p>
            @if($readiness['blocker'])
                <p class="text-gray-700">Blocker: {{ $readiness['blocker'] }}</p>
            @endif
            @if($readiness['blocking_ticket'])
                <p class="text-sm text-gray-600">Ticket #{{ $readiness['blocking_ticket']->id }} ({{ $readiness['blocking_ticket']->severity }}, {{ $readiness['blocking_ticket']->state }})</p>
            @endif
        </section>

        <section class="bg-white shadow rounded p-4 mb-6">
            <h2 class="text-lg font-bold mb-3">Calibration and safety records</h2>
            @forelse($calibrationRecords as $record)
                @php($certificateStatus = $calibrationStatuses[$record->id]['status'])
                <article class="border-b py-3 last:border-b-0">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <strong class="capitalize">{{ $record->check_type }}</strong>
                            <span class="text-sm text-gray-600">· {{ $record->checked_at->format('Y-m-d H:i') }} · {{ strtoupper($record->result) }}</span>
                        </div>
                        <span class="text-sm font-semibold {{ $certificateStatus === 'verified' ? 'text-green-700' : 'text-red-700' }}">
                            @switch($certificateStatus)
                                @case('verified') Certificate verified @break
                                @case('altered') Certificate altered or hash mismatch @break
                                @case('invalid_reference') Invalid certificate reference @break
                                @default Certificate missing
                            @endswitch
                        </span>
                    </div>
                    @if($record->valid_until)
                        <p class="text-sm text-gray-600">Valid until {{ $record->valid_until->format('Y-m-d H:i') }}</p>
                    @endif
                    @if($record->notes)
                        <p class="mt-1 text-sm text-gray-700">{{ $record->notes }}</p>
                    @endif
                    @if($record->readings)
                        <ul class="mt-2 space-y-1 text-sm text-gray-700">
                            @foreach($record->readings as $reading)
                                <li>{{ $reading['name'] }}: {{ $reading['value'] }} {{ $reading['unit'] ?? '' }}</li>
                            @endforeach
                        </ul>
                    @endif
                    <p class="mt-1 break-all font-mono text-xs text-gray-500">SHA-256: {{ $record->certificate_sha256 ?? 'not recorded' }}</p>
                    @if($certificateStatus === 'verified' && in_array(auth()->user()->role, ['biomedical_engineer', 'supervisor', 'administrator', 'auditor'], true))
                        <a class="mt-1 inline-block text-sm text-blue-700 underline" href="{{ route('calibration-records.download', [$asset, $record]) }}">Download certificate</a>
                    @endif
                </article>
            @empty
                <p class="text-sm text-gray-500">No calibration or safety records have been recorded.</p>
            @endforelse

            @if(in_array(auth()->user()->role, ['biomedical_engineer', 'supervisor'], true))
                <form action="{{ route('calibration-records.store', $asset) }}" method="POST" enctype="multipart/form-data" class="mt-5 border-t pt-4">
                    @csrf
                    <h3 class="font-semibold">Record a check</h3>
                    @if($errors->any())
                        <div class="mt-2 rounded bg-red-50 p-3 text-sm text-red-700">
                            <ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                        </div>
                    @endif
                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <label class="text-sm">Check type
                            <select name="check_type" required class="mt-1 w-full rounded border p-2">
                                <option value="calibration" @selected(old('check_type') === 'calibration')>Calibration</option>
                                <option value="safety" @selected(old('check_type') === 'safety')>Safety</option>
                            </select>
                        </label>
                        <label class="text-sm">Result
                            <select name="result" required class="mt-1 w-full rounded border p-2">
                                <option value="pass" @selected(old('result') === 'pass')>Pass</option>
                                <option value="fail" @selected(old('result') === 'fail')>Fail</option>
                            </select>
                        </label>
                        <label class="text-sm">Checked at
                            <input type="datetime-local" name="checked_at" value="{{ old('checked_at') }}" required class="mt-1 w-full rounded border p-2">
                        </label>
                        <label class="text-sm">Valid until
                            <input type="datetime-local" name="valid_until" value="{{ old('valid_until') }}" required class="mt-1 w-full rounded border p-2">
                        </label>
                    </div>
                    <div class="mt-4" x-data="{ readings: [{ name: '', value: '', unit: '' }] }">
                        <h4 class="text-sm font-semibold">Readings</h4>
                        <template x-for="(reading, index) in readings" :key="index">
                            <div class="mt-2 grid gap-2 sm:grid-cols-3">
                                <input x-model="reading.name" x-bind:name="`readings[${index}][name]`" placeholder="Reading name" required class="rounded border p-2 text-sm">
                                <input x-model="reading.value" x-bind:name="`readings[${index}][value]`" type="number" step="any" placeholder="Value" required class="rounded border p-2 text-sm">
                                <div class="flex gap-2">
                                    <input x-model="reading.unit" x-bind:name="`readings[${index}][unit]`" placeholder="Unit" class="min-w-0 flex-1 rounded border p-2 text-sm">
                                    <button type="button" x-on:click="if (readings.length > 1) readings.splice(index, 1)" class="text-sm text-red-700">Remove</button>
                                </div>
                            </div>
                        </template>
                        <button type="button" x-on:click="readings.push({ name: '', value: '', unit: '' })" class="mt-2 text-sm text-blue-700 underline">Add reading</button>
                    </div>
                    <label class="mt-4 block text-sm">Notes
                        <textarea name="notes" rows="2" class="mt-1 w-full rounded border p-2">{{ old('notes') }}</textarea>
                    </label>
                    <label class="mt-4 block text-sm">Certificate (PDF, JPEG or PNG; max 10 MB)
                        <input type="file" name="certificate" accept=".pdf,.jpg,.jpeg,.png" required class="mt-1 block w-full text-sm">
                    </label>
                    <button type="submit" class="mt-4 rounded bg-blue-600 px-4 py-2 text-white">Save calibration record</button>
                </form>
            @endif
        </section>

        <section class="bg-white shadow rounded p-4 mb-6">
            <h2 class="text-lg font-bold mb-3">Quarantine and out-of-service holds</h2>
            @forelse($readiness['active_holds'] as $hold)
                <div class="flex justify-between items-center border-b py-2">
                    <span>{{ str_replace('_', ' ', $hold->type) }}: {{ $hold->reason }}</span>
                    @if(\App\Support\Role::is(auth()->user(), \App\Support\Role::SUPERVISOR))
                        <form action="{{ route('assets.holds.release', [$asset, $hold]) }}" method="POST">
                            @csrf
                            <button class="text-blue-700 underline">Release hold</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-gray-500 mb-3">No active holds.</p>
            @endforelse
            @if(\App\Support\Role::is(auth()->user(), \App\Support\Role::SUPERVISOR))
                <form action="{{ route('assets.holds.create', $asset) }}" method="POST" class="mt-4 flex flex-wrap gap-2">
                    @csrf
                    <select name="type" class="border rounded p-2" required>
                        <option value="quarantine">Quarantine</option>
                        <option value="out_of_service">Out of service</option>
                    </select>
                    <input name="reason" class="border rounded p-2 flex-1" placeholder="Reason for hold" required>
                    <button class="bg-red-600 text-white px-4 py-2 rounded">Activate hold</button>
                </form>
            @endif
        </section>

        <section class="bg-white shadow rounded p-4 mb-6">
            <h2 class="text-lg font-bold mb-3">Event-derived downtime ledger</h2>
            <div class="grid grid-cols-3 gap-3 mb-4 text-sm">
                <p>Planned: <strong>{{ $downtime['planned_minutes'] }} min</strong></p>
                <p>Unplanned: <strong>{{ $downtime['unplanned_minutes'] }} min</strong></p>
                <p>Total: <strong>{{ $downtime['total_minutes'] }} min</strong></p>
            </div>
            @if($downtime['intervals'])
                <ul class="divide-y mb-4">
                    @foreach($downtime['intervals'] as $interval)
                        <li class="py-2 flex justify-between">
                            <span>{{ ucfirst($interval['cause']) }} · {{ $interval['start']->format('Y-m-d H:i') }} – {{ $interval['end']->format('Y-m-d H:i') }}</span>
                            <strong>{{ $interval['minutes'] }} min</strong>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-gray-500 mb-4">No operational downtime intervals recorded.</p>
            @endif

            @forelse($activeDowntimes as $event)
                <div class="flex justify-between items-center border-t py-2">
                    <span>Open {{ $event->cause_type }} interval · {{ $event->reason }} · started {{ $event->occurred_at->format('Y-m-d H:i') }}</span>
                    @if(\App\Support\Role::is(auth()->user(), \App\Support\Role::ENGINEER, \App\Support\Role::SUPERVISOR))
                        <form action="{{ route('assets.downtime.end', [$asset, $event]) }}" method="POST">
                            @csrf
                            <button class="text-blue-700 underline">End interval</button>
                        </form>
                    @endif
                </div>
            @empty
            @endforelse

            @if(\App\Support\Role::is(auth()->user(), \App\Support\Role::ENGINEER, \App\Support\Role::SUPERVISOR))
                <form action="{{ route('assets.downtime.start', $asset) }}" method="POST" class="mt-4 flex flex-wrap gap-2">
                    @csrf
                    <select name="cause_type" class="border rounded p-2" required>
                        <option value="unplanned">Unplanned</option>
                        <option value="planned">Planned</option>
                    </select>
                    <select name="ticket_id" class="border rounded p-2">
                        <option value="">No linked ticket</option>
                        @foreach($asset->tickets as $ticket)
                            <option value="{{ $ticket->id }}">Ticket #{{ $ticket->id }} · {{ $ticket->severity ?? 'unclassified' }}</option>
                        @endforeach
                    </select>
                    <input name="reason" class="border rounded p-2 flex-1" placeholder="Downtime cause" required>
                    <button class="bg-blue-600 text-white px-4 py-2 rounded">Start interval</button>
                </form>
            @endif
        </section>

        <!-- List existing items -->
        <div class="bg-white shadow rounded mb-6">
            <ul class="divide-y divide-gray-200">
                @forelse($asset->commissioningChecklists as $item)
                    <li class="p-4 flex justify-between items-center">
                        <div>
                            <span class="font-semibold">{{ $item->item_name }}</span>
                            @if($item->is_mandatory)
                                <span class="text-xs bg-red-100 text-red-800 px-2 py-1 rounded ml-2">Mandatory</span>
                            @endif
                        </div>
                        <div class="flex items-center space-x-4">
                            @if($item->is_passed)
                                <span class="text-green-600 font-bold">PASSED</span>
                            @else
                                <span class="text-red-600 font-bold">PENDING</span>
                            @endif
                            
                            @if(\App\Support\Role::is(auth()->user(), \App\Support\Role::ENGINEER, \App\Support\Role::SUPERVISOR))
                                <form action="{{ route('assets.checklist.toggle', [$asset, $item]) }}" method="POST">
                                    @csrf
                                    <button class="text-sm underline {{ $item->is_passed ? 'text-red-500' : 'text-green-500' }}">
                                        Mark as {{ $item->is_passed ? 'Pending' : 'Passed' }}
                                    </button>
                                </form>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="p-4 text-gray-500 text-center">No checklist items yet.</li>
                @endforelse
            </ul>
        </div>

        <!-- Add new item form -->
        <div class="bg-white shadow rounded p-4">
            <h2 class="text-lg font-bold mb-4">Add Checklist Item</h2>
            @if(\App\Support\Role::is(auth()->user(), \App\Support\Role::ENGINEER, \App\Support\Role::SUPERVISOR))
                <form action="{{ route('assets.checklist.add', $asset) }}" method="POST" class="flex items-center space-x-4">
                    @csrf
                    <input type="text" name="item_name" placeholder="e.g. Electrical Safety Test" class="border p-2 rounded w-full" required>
                    <label class="flex items-center space-x-2">
                        <input type="checkbox" name="is_mandatory" value="1" checked class="form-checkbox">
                        <span>Mandatory</span>
                    </label>
                    <button type="submit" class="bg-blue-500 text-white px-4 py-2 rounded">Add</button>
                </form>
            @endif
        </div>
    </div>
</body>
</html>
