@extends('layouts.app')

@section('title', 'Custody Transfers')
@section('header', 'Custody Transfers — Two-Person Handover')

@section('content')
<div class="space-y-8">
    @if($errors->any())
        <div class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
            <ul class="list-disc pl-5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 class="text-lg font-semibold text-slate-800">Initiate Custody Transfer</h3>
        <p class="mt-1 text-sm text-slate-600">
            A transfer completes only after both the designated sender and receiver confirm. The same person cannot be both parties.
        </p>

        <form action="{{ route('custody-transfers.store') }}" method="POST" class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
            @csrf
            <div>
                <label class="block text-sm font-medium text-slate-700">Asset</label>
                <select name="asset_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="">Select an asset...</option>
                    @foreach($assets as $asset)
                        <option value="{{ $asset->id }}" @selected(old('asset_id') == $asset->id)>
                            {{ $asset->name }} ({{ $asset->serial_number }}) — custodian: {{ $asset->custodian?->name ?? 'none' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">Sender (current holder)</label>
                <select name="from_user_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="">Select sender...</option>
                    @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected(old('from_user_id') == $user->id)>{{ $user->name }} ({{ $user->role }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">Receiver</label>
                <select name="to_user_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    <option value="">Select receiver...</option>
                    @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected(old('to_user_id') == $user->id)>{{ $user->name }} ({{ $user->role }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">Notes</label>
                <input type="text" name="notes" value="{{ old('notes') }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">Acting as (Store keeper/Admin)</label>
                <select name="acting_user_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    @foreach($users as $user)
                        <option value="{{ $user->id }}" @selected(old('acting_user_id') == $user->id)>{{ $user->name }} ({{ $user->role }})</option>
                    @endforeach
                </select>
            </div>
            <div class="md:col-span-2">
                <button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">Initiate Transfer</button>
            </div>
        </form>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 bg-slate-50 px-6 py-4">
            <h3 class="text-lg font-semibold text-slate-800">Custody Transfers</h3>
        </div>
        <div class="divide-y divide-slate-100">
            @forelse($transfers as $transfer)
                <div class="p-6">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h4 class="text-lg font-semibold text-slate-800">
                                {{ $transfer->asset->name }} ({{ $transfer->asset->serial_number }})
                            </h4>
                            <p class="text-sm text-slate-600">
                                Sender: {{ $transfer->sender->name }} → Receiver: {{ $transfer->receiver->name }}
                            </p>
                            <p class="text-sm text-slate-500">
                                Initiated by {{ $transfer->initiator->name }} · {{ $transfer->created_at->format('Y-m-d H:i') }}
                            </p>
                        </div>
                        <span class="rounded-full px-3 py-1 text-xs font-medium {{ $transfer->isCompleted() ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">
                            {{ $transfer->status }}
                        </span>
                    </div>

                    <div class="mt-4 grid grid-cols-1 gap-3 text-sm text-slate-600 md:grid-cols-3">
                        <div>
                            <span class="font-medium text-slate-700">Sender confirmation:</span>
                            {{ $transfer->sender_confirmed_at?->format('Y-m-d H:i') ?? 'pending' }}
                        </div>
                        <div>
                            <span class="font-medium text-slate-700">Receiver confirmation:</span>
                            {{ $transfer->receiver_confirmed_at?->format('Y-m-d H:i') ?? 'pending' }}
                        </div>
                        <div>
                            <span class="font-medium text-slate-700">Completed:</span>
                            {{ $transfer->completed_at?->format('Y-m-d H:i') ?? 'not yet' }}
                        </div>
                    </div>

                    @if($transfer->isPending())
                        <div class="mt-4 flex flex-wrap items-end gap-4 border-t border-slate-100 pt-4">
                            @if($transfer->sender_confirmed_at === null)
                                <form action="{{ route('custody-transfers.sender-confirm', $transfer) }}" method="POST" class="flex items-end gap-2">
                                    @csrf
                                    <div>
                                        <label class="block text-xs font-medium text-slate-600">Acting as sender</label>
                                        <select name="acting_user_id" required class="mt-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                            @foreach($users as $user)
                                                <option value="{{ $user->id }}" @selected($user->id === $transfer->from_user_id)>{{ $user->name }} ({{ $user->role }})</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-medium text-white hover:bg-blue-700">Confirm as Sender</button>
                                </form>
                            @endif

                            @if($transfer->receiver_confirmed_at === null)
                                <form action="{{ route('custody-transfers.receiver-confirm', $transfer) }}" method="POST" class="flex items-end gap-2">
                                    @csrf
                                    <div>
                                        <label class="block text-xs font-medium text-slate-600">Acting as receiver</label>
                                        <select name="acting_user_id" required class="mt-1 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                            @foreach($users as $user)
                                                <option value="{{ $user->id }}" @selected($user->id === $transfer->to_user_id)>{{ $user->name }} ({{ $user->role }})</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <button type="submit" class="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-medium text-white hover:bg-emerald-700">Confirm as Receiver</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </div>
            @empty
                <div class="p-6 text-center text-sm text-slate-500">No custody transfers recorded.</div>
            @endforelse
        </div>
    </div>
</div>
@endsection