@extends('layouts.app')

@section('title', 'Notifications')
@section('header', 'Notifications')

@section('content')
    @php
        $roleSummary = match (\App\Support\Role::of(auth()->user())) {
            \App\Support\Role::ENGINEER => 'You receive reminders for due/overdue PM plans, SLA breaches on assigned tickets, assigned corrective actions, and custody handovers.',
            \App\Support\Role::SUPERVISOR => 'You receive reminders for due/overdue PM plans, SLA escalations, pending PM deferrals, and custody handovers.',
            \App\Support\Role::ADMINISTRATOR => 'You receive reminders for level-2 SLA escalations, pending PM deferrals, expiring warranties/AMCs, open gap findings, and custody handovers.',
            \App\Support\Role::STORE_KEEPER => 'You receive reminders for pending spare-parts requisitions, crated equipment awaiting installation, and custody handovers.',
            \App\Support\Role::AUDITOR => 'You receive reminders for open gap findings and custody handovers involving you.',
            default => 'You receive reminders for open tickets you reported, unavailability on your authorized equipment categories, and custody handovers involving you.',
        };
    @endphp

    <div class="mx-auto max-w-5xl space-y-4">
        <div class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm font-medium text-slate-800">In-app notifications &amp; reminders</p>
                <p class="mt-0.5 text-xs text-slate-500">{{ $roleSummary }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <form method="POST" action="{{ route('notifications.generate') }}">
                    @csrf
                    <button type="submit" class="rounded-lg bg-teal-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-teal-700">
                        Check for notifications
                    </button>
                </form>
                @if($unreadCount > 0)
                    <form method="POST" action="{{ route('notifications.read-all') }}">
                        @csrf
                        <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-100">
                            Mark all read ({{ $unreadCount }})
                        </button>
                    </form>
                @endif
            </div>
        </div>

        <div class="flex items-center gap-2">
            <a href="{{ route('notifications.index') }}"
               class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $status === 'all' ? 'bg-slate-800 text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50' }}">
                All
            </a>
            <a href="{{ route('notifications.index', ['status' => 'unread']) }}"
               class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $status === 'unread' ? 'bg-slate-800 text-white' : 'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50' }}">
                Unread ({{ $unreadCount }})
            </a>
        </div>

        @forelse($reminders as $reminder)
            @php
                $targetPath = parse_url($reminder->url, PHP_URL_PATH) ?: $reminder->url;
                $targetQuery = parse_url($reminder->url, PHP_URL_QUERY);
                $targetUrl = $targetQuery ? "{$targetPath}?{$targetQuery}" : $targetPath;
            @endphp
            <article class="rounded-lg border {{ $reminder->read_at ? 'border-slate-200 bg-white' : 'border-teal-300 bg-teal-50' }} p-5 shadow-sm">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="font-semibold text-slate-900">{{ $reminder->title }}</h2>
                            @unless($reminder->read_at)
                                <span class="rounded-full bg-teal-700 px-2 py-0.5 text-xs font-medium text-white">New</span>
                            @endunless
                        </div>
                        <p class="text-sm text-slate-700">{{ $reminder->message }}</p>
                        <p class="text-xs text-slate-500">{{ $reminder->created_at->format('M d, Y H:i') }}</p>
                    </div>
                    <div class="flex shrink-0 items-center gap-3">
                        <a href="{{ $targetUrl }}" class="text-sm font-medium text-teal-800 underline">Open</a>
                        @unless($reminder->read_at)
                            <form method="POST" action="{{ route('notifications.read', $reminder) }}">
                                @csrf
                                <button type="submit" class="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-100">Mark read</button>
                            </form>
                        @endunless
                    </div>
                </div>
            </article>
        @empty
            <div class="rounded-lg border border-slate-200 bg-white p-8 text-center text-slate-600">
                @if($status === 'unread')
                    <p class="font-medium text-slate-700">No unread reminders.</p>
                @else
                    <p class="font-medium text-slate-700">No reminders yet.</p>
                    <p class="mt-1 text-sm text-slate-500">Click <strong>Check for notifications</strong> above to scan for due tasks, SLA breaches, and role alerts.</p>
                @endif
            </div>
        @endforelse

        {{ $reminders->links() }}
    </div>
@endsection
