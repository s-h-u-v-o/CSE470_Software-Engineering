<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * F12: a preventive-maintenance plan for one asset or one asset category.
 *
 * The plan stores the derived `next_due_at` snapshot instead of deriving it
 * live. That is deliberate: adding a new interval version must not rewrite a
 * due date that was already computed from an older version.
 *
 * @property int $id
 * @property int|null $asset_id
 * @property int|null $asset_category_id
 * @property string $name
 * @property bool $is_active
 * @property int|null $due_version_id
 * @property Carbon|null $last_completed_at
 * @property Carbon|null $next_due_at
 */
class PmPlan extends Model
{
    protected $fillable = [
        'asset_id',
        'asset_category_id',
        'name',
        'duration_minutes',
        'criticality_weight',
        'is_active',
        'last_completed_at',
        'next_due_at',
        'due_version_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'criticality_weight' => 'integer',
            'is_active' => 'boolean',
            'last_completed_at' => 'datetime',
            'next_due_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PmPlan $plan) {
            $hasAsset = $plan->asset_id !== null;
            $hasCategory = $plan->asset_category_id !== null;

            if ($hasAsset === $hasCategory) {
                throw new LogicException('A PM plan must target exactly one asset or one asset category.');
            }
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    /**
     * Versions are returned in version order; the last item is the newest.
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PmPlanVersion::class)->orderBy('version_number');
    }

    public function dueVersion(): BelongsTo
    {
        return $this->belongsTo(PmPlanVersion::class, 'due_version_id');
    }

    /** F13 deferral requests, newest first. */
    public function deferrals(): HasMany
    {
        return $this->hasMany(PmDeferral::class)->orderByDesc('requested_at')->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOverdue(Builder $query, ?\DateTimeInterface $at = null): Builder
    {
        $at = $at === null ? now() : Carbon::instance($at);

        return $query
            ->where('is_active', true)
            ->whereNotNull('next_due_at')
            ->where('next_due_at', '<', $at);
    }

    public function targetLabel(): string
    {
        if ($this->asset !== null) {
            return $this->asset->name;
        }

        return ($this->category?->name ?? 'Unknown category').' (category)';
    }

    public function targetType(): string
    {
        return $this->asset_id !== null ? 'asset' : 'category';
    }
}
