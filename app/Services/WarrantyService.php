<?php

namespace App\Services;

use App\Models\WarrantyTerm;
use Carbon\Carbon;

class WarrantyService
{
    /**
     * Find warranties/AMCs that are expiring within the next X days.
     */
    public function getExpiringTerms(int $days = 30)
    {
        return WarrantyTerm::with('asset')
            ->where('end_date', '>=', now()->startOfDay())
            ->where('end_date', '<=', now()->addDays($days)->endOfDay())
            ->get();
    }

    /**
     * Gap Rule G2: Find active warranties on assets that are NOT commissioned yet.
     * (Wasting warranty time while the machine sits in a crate).
     */
    public function getWarrantyOnUncommissionedAssets()
    {
        return WarrantyTerm::with('asset')
            ->where('end_date', '>=', now()->startOfDay())
            ->whereHas('asset', function ($query) {
                // The asset is NOT commissioned and NOT retired
                $query->whereNotIn('lifecycle_state', ['commissioned', 'retired']);
            })
            ->get();
    }
}