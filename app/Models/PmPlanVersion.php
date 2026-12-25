<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * F12: one immutable interval version of a PM plan.
 *
 * Changing an interval appends a new row. Existing rows are never edited, so
 * the interval that produced a past due date stays reconstructable.
 *
 * @property int $id
 * @property int $pm_plan_id
 * @property int $version_number
 * @property int $interval_days
 * @property \Illuminate\Support\Carbon $effective_from
 */
class PmPlanVersion extends Model
{
    protected $fillable = [
        'pm_plan_id',
        'version_number',
        'interval_days',
        'effective_from',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'interval_days' => 'integer',
            'effective_from' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PmPlanVersion $version) {
            if ($version->interval_days === null || $version->interval_days < 1) {
                throw new LogicException('A PM interval must be at least one day.');
            }
        });

        static::updating(function () {
            throw new LogicException('PM plan versions are immutable. Add a new version instead.');
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PmPlan::class, 'pm_plan_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
