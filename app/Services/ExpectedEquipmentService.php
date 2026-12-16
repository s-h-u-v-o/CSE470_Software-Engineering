<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\ExpectedEquipment;
use App\Models\User;
use App\Support\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpectedEquipmentService
{
    public function __construct(private AuditChainService $audit)
    {
    }

    public function create(User $actor, array $data): ExpectedEquipment
    {
        Role::require($actor, 'manage expected equipment', Role::ADMINISTRATOR);

        $categoryId = (int) $data['asset_category_id'];
        $name = trim((string) $data['name']);
        $quantity = (int) $data['required_quantity'];

        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => 'The expected equipment name is required.',
            ]);
        }

        if ($quantity < 1) {
            throw ValidationException::withMessages([
                'required_quantity' => 'Required quantity must be at least 1.',
            ]);
        }

        $this->assertUnique($categoryId, $name);

        return DB::transaction(function () use ($actor, $categoryId, $name, $quantity, $data) {
            $entry = ExpectedEquipment::create([
                'asset_category_id' => $categoryId,
                'name' => $name,
                'required_quantity' => $quantity,
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
            ]);

            $this->audit->append('expected_equipment.created', [
                'asset_category_id' => $categoryId,
                'name' => $name,
                'required_quantity' => $quantity,
            ], $actor, $entry);

            return $entry;
        });
    }

    public function update(User $actor, ExpectedEquipment $entry, array $data): ExpectedEquipment
    {
        Role::require($actor, 'manage expected equipment', Role::ADMINISTRATOR);

        $categoryId = (int) ($data['asset_category_id'] ?? $entry->asset_category_id);
        $name = trim((string) ($data['name'] ?? $entry->name));
        $quantity = (int) ($data['required_quantity'] ?? $entry->required_quantity);

        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => 'The expected equipment name is required.',
            ]);
        }

        if ($quantity < 1) {
            throw ValidationException::withMessages([
                'required_quantity' => 'Required quantity must be at least 1.',
            ]);
        }

        $this->assertUnique($categoryId, $name, $entry->id);

        $notes = array_key_exists('notes', $data)
            ? (filled($data['notes']) ? trim((string) $data['notes']) : null)
            : $entry->notes;

        return DB::transaction(function () use ($actor, $entry, $categoryId, $name, $quantity, $notes) {
            $entry->update([
                'asset_category_id' => $categoryId,
                'name' => $name,
                'required_quantity' => $quantity,
                'notes' => $notes,
            ]);

            $this->audit->append('expected_equipment.updated', [
                'asset_category_id' => $categoryId,
                'name' => $name,
                'required_quantity' => $quantity,
            ], $actor, $entry);

            return $entry->refresh();
        });
    }

    public function delete(User $actor, ExpectedEquipment $entry): void
    {
        Role::require($actor, 'manage expected equipment', Role::ADMINISTRATOR);

        DB::transaction(function () use ($actor, $entry) {
            $entry->delete();

            $this->audit->append('expected_equipment.deleted', [
                'asset_category_id' => (int) $entry->asset_category_id,
                'name' => $entry->name,
                'required_quantity' => (int) $entry->required_quantity,
            ], $actor, $entry);
        });
    }

    /**
     * Compare the configured expected list against the non-retired asset registry.
     */
    public function report(): array
    {
        $expected = ExpectedEquipment::query()
            ->with('category')
            ->orderBy('asset_category_id')
            ->orderBy('name')
            ->get();

        $assets = Asset::query()
            ->with('category')
            ->where('lifecycle_state', '!=', 'retired')
            ->get();

        $expectedKeys = [];
        $rows = [];

        foreach ($expected as $entry) {
            $normalizedName = mb_strtolower(trim($entry->name));
            $expectedKeys[$entry->asset_category_id . '|' . $normalizedName] = true;

            $actual = $assets->filter(function (Asset $asset) use ($entry, $normalizedName) {
                return (int) $asset->asset_category_id === (int) $entry->asset_category_id
                    && mb_strtolower(trim($asset->name)) === $normalizedName;
            })->count();

            $required = (int) $entry->required_quantity;

            $rows[] = [
                'id' => $entry->id,
                'asset_category_id' => (int) $entry->asset_category_id,
                'category_name' => $entry->category?->name,
                'name' => $entry->name,
                'required_quantity' => $required,
                'actual_quantity' => $actual,
                'missing' => max(0, $required - $actual),
                'surplus' => max(0, $actual - $required),
            ];
        }

        $missing = array_values(array_filter($rows, fn (array $row) => $row['missing'] > 0));
        $surplus = array_values(array_filter($rows, fn (array $row) => $row['surplus'] > 0));

        $unlistedAssets = $expected->isEmpty()
            ? collect()
            : $assets->filter(function (Asset $asset) use ($expectedKeys) {
                $key = (int) $asset->asset_category_id . '|' . mb_strtolower(trim($asset->name));

                return ! isset($expectedKeys[$key]);
            })->values();

        return [
            'configured' => $expected->isNotEmpty(),
            'expected' => $rows,
            'missing' => $missing,
            'surplus' => $surplus,
            'unlisted_assets' => $unlistedAssets,
            'summary' => [
                'expected_count' => $expected->count(),
                'missing_total' => array_sum(array_column($missing, 'missing')),
                'surplus_total' => array_sum(array_column($surplus, 'surplus')),
                'unlisted_count' => $unlistedAssets->count(),
            ],
        ];
    }

    private function assertUnique(int $assetCategoryId, string $name, ?int $ignoreId = null): void
    {
        $query = ExpectedEquipment::query()
            ->where('asset_category_id', $assetCategoryId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))]);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'name' => 'This expected equipment already exists for the selected category.',
            ]);
        }
    }
}