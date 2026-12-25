@extends('layouts.app')

@section('title', 'Gap Findings')
@section('header', 'Gap Findings')

@section('content')
<div class="space-y-6">
    <section class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h2 class="text-lg font-semibold text-slate-800">Enabled checks</h2>
                <p class="mt-1 text-sm text-slate-500">
                    A finding identifies a record or workflow gap; it does not prove a physical fault.
                </p>
                <p class="mt-3 text-sm text-slate-700">
                    <span class="font-medium">Active rule codes</span>: {{ $enabledCodes ? implode(', ', $enabledCodes) : 'None' }}
                </p>
                @if($notEnabled)
                    <ul class="mt-2 space-y-1 text-sm text-amber-700">
                        @foreach($notEnabled as $code => $dependency)
                            <li>{{ $code }} is not enabled: {{ $dependency }}.</li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <form action="{{ route('findings.scan') }}" method="POST">
                @csrf
                <button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-teal-700">
                    Run gap scan
                </button>
            </form>
        </div>
    </section>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-3 border-b border-slate-200 bg-slate-50 px-6 py-5 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-lg font-semibold text-slate-800">Recorded findings</h2>
                <p class="mt-1 text-sm text-slate-500">Findings recur on later scans if the condition remains; resolved items remain available for review.</p>
            </div>
            <form method="GET" action="{{ route('findings.index') }}" class="flex items-center gap-2">
                <label for="finding-status" class="text-sm font-medium text-slate-700">Show</label>
                <select id="finding-status" name="status" class="rounded-lg border-slate-300 text-sm shadow-sm">
                    <option value="open" @selected($status === 'open')>Open</option>
                    <option value="resolved" @selected($status === 'resolved')>Resolved</option>
                    <option value="all" @selected($status === 'all')>All</option>
                </select>
                <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100">Filter</button>
            </form>
        </div>

        <div class="divide-y divide-slate-100">
            @forelse($findings as $finding)
                <article class="space-y-2 p-6">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700">{{ $finding->code }}</span>
                        @if($finding->resolved_at)
                            <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-medium text-emerald-800">Resolved {{ $finding->resolved_at->format('M d, Y H:i') }}</span>
                        @else
                            <span class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800">Open</span>
                        @endif
                        <span class="text-xs text-slate-500">First detected {{ $finding->first_detected_at->format('M d, Y H:i') }}</span>
                    </div>
                    <p class="font-medium text-slate-800">{{ $finding->message }}</p>
                    <p class="text-sm text-slate-600"><span class="font-medium">Next step:</span> {{ $finding->next_step }}</p>
                    <details class="text-sm text-slate-600">
                        <summary class="cursor-pointer font-medium">Related record data</summary>
                        <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs">{{ json_encode($finding->records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                    </details>
                </article>
            @empty
                <p class="p-8 text-center text-sm text-slate-500">
                    No {{ $status === 'all' ? '' : $status }} findings to display.
                </p>
            @endforelse
        </div>

        @if($findings->hasPages())
            <div class="border-t border-slate-200 px-6 py-4">{{ $findings->links() }}</div>
        @endif
    </section>
</div>
@endsection
