@extends('layouts.app')

@section('title', 'Audit Trail')
@section('header', 'Audit Trail')

@section('content')
<div class="space-y-6">
    <section class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h2 class="text-lg font-semibold text-slate-800">Hash-chain verification</h2>
                <p class="mt-1 max-w-3xl text-sm text-slate-500">
                    The chain is tamper-evident, not tamper-proof. Rewriting the entire database and recomputing every hash is outside its protection.
                </p>
                @if($verification)
                    @if($verification['valid'])
                        <p class="mt-3 rounded-lg bg-emerald-50 p-3 text-sm font-medium text-emerald-800">
                            Chain verified: {{ $verification['entries_checked'] }} entries checked.
                        </p>
                    @else
                        <div class="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800">
                            <p class="font-semibold">Chain verification failed at sequence {{ $verification['first_break']['sequence'] }}.</p>
                            <p class="mt-1">{{ $verification['first_break']['detail'] }}</p>
                        </div>
                    @endif
                @else
                    <p class="mt-3 text-sm text-slate-600">Verification has not been run for this page view.</p>
                @endif
            </div>
            <a href="{{ route('audit.index', ['verify' => 1]) }}" class="w-fit rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-teal-700">
                Verify chain
            </a>
        </div>
    </section>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 bg-slate-50 px-6 py-5">
            <h2 class="text-lg font-semibold text-slate-800">Recorded events</h2>
            <p class="mt-1 text-sm text-slate-500">Newest sequence first. Payloads and hashes are shown as recorded.</p>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($entries as $entry)
                <article class="space-y-3 p-6">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold text-slate-700">#{{ $entry->sequence }}</span>
                        <span class="font-medium text-slate-900">{{ $entry->event_type }}</span>
                        <span class="text-xs text-slate-500">{{ $entry->occurred_at->format('M d, Y H:i:s') }}</span>
                    </div>
                    <dl class="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                        <div><dt class="inline font-medium text-slate-700">Actor:</dt> <dd class="inline text-slate-600">{{ $entry->actor?->name ?? 'Unavailable' }} ({{ $entry->actor_role ?? 'unknown role' }})</dd></div>
                        <div><dt class="inline font-medium text-slate-700">Subject:</dt> <dd class="inline text-slate-600">{{ $entry->subject_type ?? 'none' }}{{ $entry->subject_id === null ? '' : ' #'.$entry->subject_id }}</dd></div>
                    </dl>
                    <details class="text-sm text-slate-600">
                        <summary class="cursor-pointer font-medium">Payload and chain hashes</summary>
                        <pre class="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs">Payload: {{ json_encode($entry->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}
Previous hash: {{ $entry->prev_hash }}
Hash: {{ $entry->hash }}</pre>
                    </details>
                </article>
            @empty
                <p class="p-8 text-center text-sm text-slate-500">No audit events have been recorded.</p>
            @endforelse
        </div>
        @if($entries->hasPages())
            <div class="border-t border-slate-200 px-6 py-4">{{ $entries->links() }}</div>
        @endif
    </section>
</div>
@endsection
