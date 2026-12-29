@extends('layouts.app')

@section('title', 'Notifications')
@section('header', 'Notifications')

@section('content')
    <div class="mx-auto max-w-5xl space-y-4">
        <div class="flex items-center justify-between">
            <p class="text-sm text-slate-600">Due maintenance and breached SLA reminders.</p>
        </div>

        @forelse($reminders as $reminder)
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
                        <a href="{{ $reminder->url }}" class="text-sm font-medium text-teal-800 underline">Open</a>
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
                No reminders yet.
            </div>
        @endforelse

        {{ $reminders->links() }}
    </div>
@endsection
