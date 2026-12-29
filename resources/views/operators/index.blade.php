@extends('layouts.app')

@section('title', 'Staffing & Roster')
@section('header', 'Staffing & Roster')

@section('content')
<div class="space-y-6">
    @if($canManage)
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <!-- Grant Category Authorization -->
            <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                <h3 class="text-lg font-semibold text-slate-800">Grant Operator Authorization</h3>
                <p class="mt-1 text-sm text-slate-500">Time-bounded competency authorization (inclusive boundaries).</p>

                <form action="{{ route('operators.authorizations.store') }}" method="POST" class="mt-4 space-y-4">
                    @csrf
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="auth_user_id" class="block text-sm font-medium text-slate-700 mb-1">Operator</label>
                            <select id="auth_user_id" name="user_id" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <option value="">Select operator...</option>
                                @foreach($operators as $op)
                                    <option value="{{ $op->id }}" @selected(old('user_id') == $op->id)>{{ $op->name }} ({{ str_replace('_', ' ', $op->role) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="auth_category_id" class="block text-sm font-medium text-slate-700 mb-1">Equipment Category</label>
                            <select id="auth_category_id" name="asset_category_id" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <option value="">Select category...</option>
                                @foreach($categories as $category)
                                    <option value="{{ $category->id }}" @selected(old('asset_category_id') == $category->id)>{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="valid_from" class="block text-sm font-medium text-slate-700 mb-1">Valid from</label>
                            <input id="valid_from" type="datetime-local" name="valid_from" value="{{ old('valid_from', now()->format('Y-m-d\TH:i')) }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label for="valid_to" class="block text-sm font-medium text-slate-700 mb-1">Valid until</label>
                            <input id="valid_to" type="datetime-local" name="valid_to" value="{{ old('valid_to', now()->addMonths(6)->format('Y-m-d\TH:i')) }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">
                        Grant authorization
                    </button>
                </form>
            </div>

            <!-- Schedule Roster Shift -->
            <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                <h3 class="text-lg font-semibold text-slate-800">Schedule Roster Shift</h3>
                <p class="mt-1 text-sm text-slate-500">Half-open shifts [start, end). Adjacent shifts are allowed; overlaps are rejected.</p>

                <form action="{{ route('operators.shifts.store') }}" method="POST" class="mt-4 space-y-4">
                    @csrf
                    <div>
                        <label for="shift_user_id" class="block text-sm font-medium text-slate-700 mb-1">Operator</label>
                        <select id="shift_user_id" name="user_id" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <option value="">Select operator...</option>
                            @foreach($operators as $op)
                                <option value="{{ $op->id }}" @selected(old('user_id') == $op->id)>{{ $op->name }} ({{ str_replace('_', ' ', $op->role) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="start_time" class="block text-sm font-medium text-slate-700 mb-1">Start time</label>
                            <input id="start_time" type="datetime-local" name="start_time" value="{{ old('start_time', now()->addDay()->setTime(8, 0)->format('Y-m-d\TH:i')) }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label for="end_time" class="block text-sm font-medium text-slate-700 mb-1">End time</label>
                            <input id="end_time" type="datetime-local" name="end_time" value="{{ old('end_time', now()->addDay()->setTime(16, 0)->format('Y-m-d\TH:i')) }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <button type="submit" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900">
                        Add shift
                    </button>
                </form>
            </div>
        </div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
            <h3 class="text-lg font-semibold text-slate-800">Operator Registry</h3>
            @unless($canManage)
                <span class="text-xs text-slate-500">Read-only view (supervisors &amp; administrators can manage records)</span>
            @endunless
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wider">
                        <th class="px-6 py-4 font-semibold">Operator</th>
                        <th class="px-6 py-4 font-semibold">Authorized Categories</th>
                        <th class="px-6 py-4 font-semibold">Upcoming Shifts</th>
                        <th class="px-6 py-4 font-semibold">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($operators as $operator)
                    <tr class="hover:bg-slate-50 transition-colors align-top">
                        <td class="px-6 py-4">
                            <div class="font-medium text-slate-900">{{ $operator->name }}</div>
                            <div class="text-sm text-slate-500">{{ $operator->email }}</div>
                            <div class="text-xs capitalize text-slate-400">{{ str_replace('_', ' ', $operator->role ?? 'user') }}</div>
                        </td>
                        <td class="px-6 py-4">
                            <div class="flex flex-wrap gap-2">
                                @foreach($operator->authorizations as $auth)
                                    <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-medium {{ $auth->valid_from->lte(now()) && $auth->valid_to->gte(now()) ? 'bg-blue-100 text-blue-800' : 'bg-slate-100 text-slate-600' }}">
                                        <span>{{ $auth->assetCategory?->name ?? 'Unknown' }} ({{ $auth->valid_from->format('M d, Y') }} – {{ $auth->valid_to->format('M d, Y') }})</span>
                                        @if($canManage)
                                            <form action="{{ route('operators.authorizations.destroy', $auth) }}" method="POST" class="inline" onsubmit="return confirm('Revoke this authorization?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" title="Revoke authorization" class="text-rose-600 hover:text-rose-800 font-bold">&times;</button>
                                            </form>
                                        @endif
                                    </span>
                                @endforeach
                                @if($operator->authorizations->isEmpty())
                                    <span class="text-sm text-slate-400">No authorizations</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <div class="space-y-1">
                                @php($upcomingShifts = $operator->shifts->where('end_time', '>', now())->sortBy('start_time')->take(5))
                                @foreach($upcomingShifts as $shift)
                                    <div class="flex items-center gap-2 text-sm text-slate-600">
                                        <span>{{ $shift->start_time->format('M d, H:i') }} – {{ $shift->end_time->format('M d, H:i') }}</span>
                                        @if($canManage)
                                            <form action="{{ route('operators.shifts.destroy', $shift) }}" method="POST" class="inline" onsubmit="return confirm('Remove this shift?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="text-xs text-rose-600 hover:underline">Remove</button>
                                            </form>
                                        @endif
                                    </div>
                                @endforeach
                                @if($upcomingShifts->isEmpty())
                                    <span class="text-sm text-slate-400">No upcoming shifts</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            @if($operator->shifts->where('start_time', '<=', now())->where('end_time', '>', now())->isNotEmpty())
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800">On Shift</span>
                            @else
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-800">Off Shift</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="4" class="px-6 py-10 text-center text-slate-500">No operators registered.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
