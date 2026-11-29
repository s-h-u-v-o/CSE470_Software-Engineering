@extends('layouts.app')

@section('title', 'Staffing & Roster')
@section('header', 'Staffing & Roster')

@section('content')
<div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
    <div class="px-6 py-5 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
        <h3 class="text-lg font-semibold text-slate-800">Operator Registry</h3>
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
                <tr class="hover:bg-slate-50 transition-colors">
                    <td class="px-6 py-4">
                        <div class="font-medium text-slate-900">{{ $operator->name }}</div>
                        <div class="text-sm text-slate-500">{{ $operator->email }}</div>
                    </td>
                    <td class="px-6 py-4">
                        <div class="flex flex-wrap gap-2">
                            @foreach($operator->authorizations as $auth)
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                                    {{ $auth->assetCategory->name }} (valid until {{ \Carbon\Carbon::parse($auth->valid_to)->format('M d, Y') }})
                                </span>
                            @endforeach
                            @if($operator->authorizations->isEmpty())
                                <span class="text-sm text-slate-400">No authorizations</span>
                            @endif
                        </div>
                    </td>
                    <td class="px-6 py-4">
                        <div class="space-y-1">
                            @foreach($operator->shifts->where('end_time', '>=', now())->sortBy('start_time')->take(3) as $shift)
                                <div class="text-sm text-slate-600">
                                    {{ \Carbon\Carbon::parse($shift->start_time)->format('M d, H:i') }} - {{ \Carbon\Carbon::parse($shift->end_time)->format('H:i') }}
                                </div>
                            @endforeach
                            @if($operator->shifts->where('end_time', '>=', now())->isEmpty())
                                <span class="text-sm text-slate-400">No upcoming shifts</span>
                            @endif
                        </div>
                    </td>
                    <td class="px-6 py-4">
                        @if($operator->shifts->where('start_time', '<=', now())->where('end_time', '>=', now())->isNotEmpty())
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
@endsection