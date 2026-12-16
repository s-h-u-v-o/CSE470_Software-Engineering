@extends('layouts.app')

@section('title', 'Expected Equipment')
@section('header', 'Expected-Equipment Gap Report')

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

    <p class="text-sm text-slate-600">
        This report compares the configured expected-equipment list against the non-retired asset registry.
        The prototype list is synthetic; verify its contents against the facility's primary equipment list before operational use.
    </p>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="text-xs uppercase tracking-wide text-slate-500">Expected entries</div>
            <div class="mt-1 text-2xl font-semibold text-slate-800">{{ $report['summary']['expected_count'] }}</div>
        </div>
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 shadow-sm">
            <div class="text-xs uppercase tracking-wide text-amber-700">Missing units</div>
            <div class="mt-1 text-2xl font-semibold text-amber-800">{{ $report['summary']['missing_total'] }}</div>
        </div>
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-4 shadow-sm">
            <div class="text-xs uppercase tracking-wide text-rose-700">Surplus units</div>
            <div class="mt-1 text-2xl font-semibold text-rose-800">{{ $report['summary']['surplus_total'] }}</div>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="text-xs uppercase tracking-wide text-slate-500">Unlisted assets</div>
            <div class="mt-1 text-2xl font-semibold text-slate-800">{{ $report['summary']['unlisted_count'] }}</div>
        </div>
    </div>

    @if(! $report['configured'])
        <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-slate-600">
            No expected-equipment list is configured yet. Add entries below to enable the comparison.
        </div>
    @endif

    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 bg-slate-50 px-6 py-4">
            <h3 class="text-lg font-semibold text-slate-800">Configured Expected List</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-6 py-3">Category</th>
                        <th class="px-6 py-3">Expected Name</th>
                        <th class="px-6 py-3">Required</th>
                        <th class="px-6 py-3">Actual</th>
                        <th class="px-6 py-3">Missing</th>
                        <th class="px-6 py-3">Surplus</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($report['expected'] as $row)
                        <tr>
                            <td class="px-6 py-3">{{ $row['category_name'] }}</td>
                            <td class="px-6 py-3 font-medium text-slate-800">{{ $row['name'] }}</td>
                            <td class="px-6 py-3">{{ $row['required_quantity'] }}</td>
                            <td class="px-6 py-3">{{ $row['actual_quantity'] }}</td>
                            <td class="px-6 py-3 {{ $row['missing'] > 0 ? 'font-semibold text-amber-700' : '' }}">{{ $row['missing'] }}</td>
                            <td class="px-6 py-3 {{ $row['surplus'] > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $row['surplus'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-6 text-center text-slate-500">No expected equipment configured.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if(count($report['missing']) > 0)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-6">
            <h3 class="text-lg font-semibold text-amber-900">Missing Equipment</h3>
            <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-amber-900">
                @foreach($report['missing'] as $row)
                    <li>{{ $row['category_name'] }} — {{ $row['name'] }}: missing {{ $row['missing'] }} (required {{ $row['required_quantity'] }}, actual {{ $row['actual_quantity'] }}).</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if(count($report['surplus']) > 0 || $report['unlisted_assets']->isNotEmpty())
        <div class="rounded-xl border border-rose-200 bg-rose-50 p-6">
            <h3 class="text-lg font-semibold text-rose-900">Surplus / Unlisted Equipment</h3>
            <ul class="mt-3 list-disc space-y-1 pl-5 text-sm text-rose-900">
                @foreach($report['surplus'] as $row)
                    <li>{{ $row['category_name'] }} — {{ $row['name'] }}: surplus {{ $row['surplus'] }} (required {{ $row['required_quantity'] }}, actual {{ $row['actual_quantity'] }}).</li>
                @endforeach
                @foreach($report['unlisted_assets'] as $asset)
                    <li>Unlisted asset: {{ $asset->category?->name }} — {{ $asset->name }} ({{ $asset->serial_number }}).</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-2">
        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 class="text-lg font-semibold text-slate-800">Add Expected Equipment</h3>
            <form action="{{ route('expected-equipment.store') }}" method="POST" class="mt-4 space-y-4">
                @csrf
                <div>
                    <label class="block text-sm font-medium text-slate-700">Category</label>
                    <select name="asset_category_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        <option value="">Select a category...</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}" @selected(old('asset_category_id') == $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">Expected equipment name</label>
                    <input type="text" name="name" value="{{ old('name') }}" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">Required quantity</label>
                    <input type="number" name="required_quantity" value="{{ old('required_quantity', 1) }}" min="1" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">Notes</label>
                    <textarea name="notes" rows="2" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">{{ old('notes') }}</textarea>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">Acting as (Admin)</label>
                    <select name="acting_user_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @foreach($users as $user)
                            <option value="{{ $user->id }}" @selected(old('acting_user_id') == $user->id)>{{ $user->name }} ({{ $user->role }})</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">Add Expected Equipment</button>
            </form>
        </div>

        <div class="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 class="text-lg font-semibold text-slate-800">Manage Entries</h3>
            <div class="mt-4 space-y-4">
                @forelse($entries as $entry)
                    <div class="rounded-lg border border-slate-200 p-4">
                        <form action="{{ route('expected-equipment.update', $entry) }}" method="POST" class="space-y-3">
                            @csrf
                            @method('PUT')
                            <div class="text-xs uppercase tracking-wide text-slate-500">{{ $entry->category?->name }}</div>
                            <input type="text" name="name" value="{{ $entry->name }}" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <div class="flex items-center gap-3">
                                <label class="text-sm text-slate-600">Required</label>
                                <input type="number" name="required_quantity" value="{{ $entry->required_quantity }}" min="1" required class="w-24 rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <input type="hidden" name="asset_category_id" value="{{ $entry->asset_category_id }}">
                            <textarea name="notes" rows="1" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">{{ $entry->notes }}</textarea>
                            <div class="flex items-center gap-2">
                                <select name="acting_user_id" required class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                    @foreach($users as $user)
                                        <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->role }})</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="rounded-lg bg-blue-600 px-3 py-2 text-xs font-medium text-white hover:bg-blue-700">Update</button>
                            </div>
                        </form>

                        <form action="{{ route('expected-equipment.destroy', $entry) }}" method="POST" class="mt-2">
                            @csrf
                            @method('DELETE')
                            <select name="acting_user_id" required class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                @foreach($users as $user)
                                    <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->role }})</option>
                                @endforeach
                            </select>
                            <button type="submit" class="ml-2 rounded-lg bg-rose-600 px-3 py-2 text-xs font-medium text-white hover:bg-rose-700">Delete</button>
                        </form>
                    </div>
                @empty
                    <p class="text-sm text-slate-500">No entries yet.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection