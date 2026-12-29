@extends('layouts.app')

@section('title', 'Asset Dashboard')
@section('header', 'Asset Dashboard')

@section('content')
<div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
    <div class="px-6 py-5 border-b border-slate-200 bg-slate-50 flex justify-between items-center">
        <h3 class="text-lg font-semibold text-slate-800">All Equipment</h3>
        @if(auth()->check() && \App\Support\Role::is(auth()->user(), \App\Support\Role::STORE_KEEPER))
            <a href="{{ route('receiving.create') }}" class="bg-teal-600 hover:bg-teal-700 text-white text-sm font-medium py-2 px-4 rounded-lg transition-colors shadow-sm">
                + Receive New Asset
            </a>
        @endif
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
            <thead>
                <tr class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wider">
                    <th class="px-6 py-4 font-semibold">Asset Details</th>
                    <th class="px-6 py-4 font-semibold">Lifecycle</th>
                    <th class="px-6 py-4 font-semibold">Technical Readiness</th>
                    <th class="px-6 py-4 font-semibold">Checklist</th>
                    <th class="px-6 py-4 font-semibold text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($assets as $asset)
                <tr class="hover:bg-slate-50 transition-colors">
                    <td class="px-6 py-4">
                        <div class="font-medium text-slate-900">{{ $asset->name }}</div>
                        <div class="text-sm text-slate-500">SN: {{ $asset->serial_number }}</div>
                    </td>
                    <td class="px-6 py-4">
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium capitalize
                            @if($asset->lifecycle_state === 'received_crated') bg-slate-100 text-slate-800
                            @elseif($asset->lifecycle_state === 'installed') bg-blue-100 text-blue-800
                            @elseif($asset->lifecycle_state === 'commissioned') bg-emerald-100 text-emerald-800
                            @else bg-rose-100 text-rose-800 @endif">
                            {{ str_replace('_', ' ', $asset->lifecycle_state) }}
                        </span>
                    </td>
                    <td class="px-6 py-4">
                        @if($asset->readiness['state'] === 'technically_ready')
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-100 text-emerald-800">Ready</span>
                        @else
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 capitalize">
                                {{ str_replace('_', ' ', $asset->readiness['state']) }}
                            </span>
                            @if($asset->readiness['blocker'])
                                <div class="text-xs text-amber-600 mt-1">{{ $asset->readiness['blocker'] }}</div>
                            @endif
                        @endif
                    </td>
                    <td class="px-6 py-4">
                        @if($asset->commissioningChecklists->isEmpty())
                            <span class="text-sm text-slate-400">No items</span>
                        @else
                            <span class="text-sm font-medium text-slate-700">{{ $asset->commissioningChecklists->count() }} items</span>
                        @endif
                    </td>
                    <td class="px-6 py-4 text-right space-x-2">
                        <a href="{{ route('assets.show', $asset) }}" class="text-sm font-medium text-teal-600 hover:text-teal-800 bg-teal-50 px-3 py-1.5 rounded-md transition-colors">Manage Checklist</a>
                        
                        @if($asset->lifecycle_state === 'received_crated' && \App\Support\Role::is(auth()->user(), \App\Support\Role::STORE_KEEPER, \App\Support\Role::ENGINEER, \App\Support\Role::SUPERVISOR))
                            <form action="{{ route('assets.transition', $asset) }}" method="POST" class="inline">
                                @csrf
                                <input type="hidden" name="state" value="installed">
                                <button class="text-sm font-medium text-blue-600 hover:text-blue-800 bg-blue-50 px-3 py-1.5 rounded-md transition-colors">Install</button>
                            </form>
                        @elseif($asset->lifecycle_state === 'installed' && \App\Support\Role::is(auth()->user(), \App\Support\Role::ENGINEER, \App\Support\Role::SUPERVISOR))
                            <form action="{{ route('assets.transition', $asset) }}" method="POST" class="inline">
                                @csrf
                                <input type="hidden" name="state" value="commissioned">
                                <button class="text-sm font-medium text-emerald-600 hover:text-emerald-800 bg-emerald-50 px-3 py-1.5 rounded-md transition-colors">Commission</button>
                            </form>
                        @elseif($asset->lifecycle_state === 'commissioned' && \App\Support\Role::is(auth()->user(), \App\Support\Role::SUPERVISOR))
                            <form action="{{ route('assets.transition', $asset) }}" method="POST" class="inline" onsubmit="return confirm('Are you sure you want to retire this asset?');">
                                @csrf
                                <input type="hidden" name="state" value="retired">
                                <input type="text" name="reason" required maxlength="2000" placeholder="Retirement reason" aria-label="Retirement reason" class="w-40 rounded border px-2 py-1">
                                <button class="text-sm font-medium text-rose-600 hover:text-rose-800 bg-rose-50 px-3 py-1.5 rounded-md transition-colors">Retire</button>
                            </form>
                        @endif
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" class="px-6 py-10 text-center text-slate-500">
                        No assets found. Receive your first asset to get started.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection