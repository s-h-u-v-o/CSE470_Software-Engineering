<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * F13 dependency: the minimal calibration/safety validity record.
 *
 * F24 will extend this with readings, certificate upload and SHA-256 checks.
 * F13 only needs the result and the validity window to decide whether a PM
 * deferral may be approved.
 */
class CalibrationRecord extends Model
{
    protected $fillable = [
        'asset_id',
        'check_type',
        'checked_at',
        'valid_until',
        'result',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'valid_until' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isFailed(): bool
    {
        return strtolower((string) $this->result) !== 'pass';
    }

    /** True when a finite validity window has already ended. */
    public function isExpiredAt(\DateTimeInterface $at): bool
    {
        return $this->valid_until !== null
            && Carbon::instance($this->valid_until)->lt(Carbon::instance($at));
    }
}
