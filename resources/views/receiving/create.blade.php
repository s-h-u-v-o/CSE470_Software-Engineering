@extends('layouts.app')

@section('title', 'Receive Equipment')
@section('header', 'Receive Equipment')

@section('content')
<div class="max-w-3xl mx-auto">
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-5 border-b border-slate-200 bg-slate-50">
            <h3 class="text-lg font-semibold text-slate-800">New Asset Receipt</h3>
            <p class="text-sm text-slate-500 mt-1">Record the arrival of equipment and its warranty terms.</p>
        </div>
        
        <form action="{{ route('receiving.store') }}" method="POST" class="p-6 space-y-6">
            @csrf
            
            <!-- Asset Details -->
            <div>
                <h4 class="text-sm font-semibold text-slate-800 uppercase tracking-wider mb-4 border-b pb-2">Asset Details</h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Asset Name</label>
                        <input type="text" name="name" value="{{ old('name') }}" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500" placeholder="e.g., X-Ray Machine 01">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Serial Number</label>
                        <input type="text" name="serial_number" value="{{ old('serial_number') }}" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500" placeholder="SN-UNIQUE-001">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Category</label>
                        <select name="asset_category_id" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                            <option value="">Select a category...</option>
                            @foreach(\App\Models\AssetCategory::all() as $category)
                                <option value="{{ $category->id }}" {{ old('asset_category_id') == $category->id ? 'selected' : '' }}>{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Received Date</label>
                        <input type="date" name="received_date" value="{{ old('received_date', date('Y-m-d')) }}" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                    </div>
                </div>
            </div>

            <!-- Warranty Terms -->
            <div>
                <h4 class="text-sm font-semibold text-slate-800 uppercase tracking-wider mb-4 border-b pb-2 mt-8">Warranty / AMC Terms</h4>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Provider Name</label>
                        <input type="text" name="provider_name" value="{{ old('provider_name') }}" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500" placeholder="e.g., GE Healthcare">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Term Type</label>
                        <select name="term_type" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                            <option value="warranty" {{ old('term_type') == 'warranty' ? 'selected' : '' }}>Warranty</option>
                            <option value="amc" {{ old('term_type') == 'amc' ? 'selected' : '' }}>AMC (Annual Maintenance Contract)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">Start Date</label>
                        <input type="date" name="start_date" value="{{ old('start_date') }}" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">End Date</label>
                        <input type="date" name="end_date" value="{{ old('end_date') }}" required class="w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-500 focus:ring-teal-500">
                    </div>
                </div>
            </div>

            <!-- Submit -->
            <div class="pt-6 border-t border-slate-200 flex justify-end">
                <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white font-medium py-2.5 px-6 rounded-lg shadow-sm transition-colors">
                    Save Receipt
                </button>
            </div>
        </form>
    </div>
</div>
@endsection