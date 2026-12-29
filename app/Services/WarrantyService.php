<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\User;
use App\Models\WarrantyTerm;
use App\Support\Role;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WarrantyService
{
    public const MANAGE_ROLES = [
        Role::STORE_KEEPER,
        Role::SUPERVISOR,
        Role::ADMINISTRATOR,
    ];

    /**
     * Find warranties/AMCs that are expiring within the next X days.
     */
    public function getExpiringTerms(int $days = 30): Collection
    {
        return WarrantyTerm::with('asset.category')
            ->where('end_date', '>=', now()->toDateString())
            ->where('end_date', '<=', now()->addDays($days)->toDateString())
            ->orderBy('end_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Gap Rule G2: Find active warranties on assets that are NOT commissioned yet.
     * (Wasting warranty time while the machine sits in a crate).
     */
    public function getWarrantyOnUncommissionedAssets(): Collection
    {
        return WarrantyTerm::with('asset.category')
            ->where('end_date', '>=', now()->toDateString())
            ->whereHas('asset', function ($query) {
                // The asset is NOT commissioned and NOT retired
                $query->whereNotIn('lifecycle_state', ['commissioned', 'retired']);
            })
            ->orderBy('end_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Find warranties/AMCs that have already ended.
     */
    public function getExpiredTerms(): Collection
    {
        return WarrantyTerm::with('asset.category')
            ->where('end_date', '<', now()->toDateString())
            ->orderByDesc('end_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * All warranty/AMC terms, soonest expiry first.
     */
    public function getAllTerms(): Collection
    {
        return WarrantyTerm::with('asset.category')
            ->orderBy('end_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Record a new warranty or AMC term for an asset (audited).
     */
    public function createTerm(User $actor, Asset $asset, array $data): WarrantyTerm
    {
        Role::require($actor, 'manage warranty and AMC terms', ...self::MANAGE_ROLES);

        return DB::transaction(function () use ($actor, $asset, $data) {
            $term = WarrantyTerm::create([
                'asset_id' => $asset->getKey(),
                'provider_name' => trim((string) $data['provider_name']),
                'term_type' => $data['term_type'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
            ]);

            app(AuditChainService::class)->append('warranty.created', [
                'warranty_term_id' => (int) $term->getKey(),
                'asset_id' => (int) $asset->getKey(),
                'provider_name' => $term->provider_name,
                'term_type' => $term->term_type,
                'start_date' => (string) $data['start_date'],
                'end_date' => (string) $data['end_date'],
            ], $actor, $term);

            return $term;
        });
    }
}