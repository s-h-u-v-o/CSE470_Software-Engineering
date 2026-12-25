<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * F24 calibration/safety record and certificate integrity metadata.
 *
 * @property int $id
 * @property int $asset_id
 * @property string $check_type
 * @property string $result
 * @property Carbon|null $valid_until
 * @property string|null $certificate_path
 * @property string|null $certificate_sha256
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
        'readings',
        'certificate_path',
        'certificate_sha256',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'valid_until' => 'datetime',
            'readings' => 'array',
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

    public function certificateVerification(): array
    {
        if (!$this->certificate_path || !$this->certificate_sha256) {
            return ['status' => 'missing', 'actual_sha256' => null];
        }

        $expectedPrefix = "calibration-certificates/{$this->asset_id}/";
        if (!str_starts_with($this->certificate_path, $expectedPrefix)
            || str_contains($this->certificate_path, '..')) {
            return ['status' => 'invalid_reference', 'actual_sha256' => null];
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($this->certificate_path)) {
            return ['status' => 'missing', 'actual_sha256' => null];
        }

        $actualHash = hash_file('sha256', $disk->path($this->certificate_path));
        if ($actualHash === false) {
            throw new RuntimeException("Unable to read calibration certificate for record #{$this->id}.");
        }

        return [
            'status' => hash_equals($this->certificate_sha256, $actualHash) ? 'verified' : 'altered',
            'actual_sha256' => $actualHash,
        ];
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
