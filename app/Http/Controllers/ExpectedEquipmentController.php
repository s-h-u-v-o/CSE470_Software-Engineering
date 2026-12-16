<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDomainActions;
use App\Models\AssetCategory;
use App\Models\ExpectedEquipment;
use App\Models\User;
use App\Services\ExpectedEquipmentService;
use Illuminate\Http\Request;

class ExpectedEquipmentController extends Controller
{
    use HandlesDomainActions;

    public function index(ExpectedEquipmentService $service)
    {
        return view('expected-equipment.index', [
            'report' => $service->report(),
            'entries' => ExpectedEquipment::with('category')
                ->orderBy('asset_category_id')
                ->orderBy('name')
                ->get(),
            'categories' => AssetCategory::orderBy('name')->get(),
            'users' => User::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, ExpectedEquipmentService $service)
    {
        $data = $request->validate([
            'asset_category_id' => 'required|integer|exists:asset_categories,id',
            'name' => 'required|string|max:255',
            'required_quantity' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:2000',
        ]);

        return $this->attempt(function () use ($request, $service, $data) {
            $service->create($this->actor($request), $data);

            return back()->with('success', 'Expected equipment entry added.');
        });
    }

    public function update(Request $request, ExpectedEquipment $expectedEquipment, ExpectedEquipmentService $service)
    {
        $data = $request->validate([
            'asset_category_id' => 'sometimes|required|integer|exists:asset_categories,id',
            'name' => 'sometimes|required|string|max:255',
            'required_quantity' => 'sometimes|required|integer|min:1',
            'notes' => 'nullable|string|max:2000',
        ]);

        return $this->attempt(function () use ($request, $service, $expectedEquipment, $data) {
            $service->update($this->actor($request), $expectedEquipment, $data);

            return back()->with('success', 'Expected equipment entry updated.');
        });
    }

    public function destroy(Request $request, ExpectedEquipment $expectedEquipment, ExpectedEquipmentService $service)
    {
        return $this->attempt(function () use ($request, $service, $expectedEquipment) {
            $service->delete($this->actor($request), $expectedEquipment);

            return back()->with('success', 'Expected equipment entry removed.');
        });
    }
}