<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $asset_id
 * @property string|null $cause_type
 * @property string|null $downtime_action
 * @property string|null $cause_key
 * @property int|null $ticket_id
 * @property int|null $actor_id
 * @property string|null $reason
 */
class StatusEvent extends Model
{
    // This allows the LifecycleService to save data into these columns
    protected $fillable = [
        'asset_id', 
        'previous_state', 
        'next_state', 
        'occurred_at', 
        'recorded_at', 
        'cause_type',
        'downtime_action',
        'cause_key',
        'ticket_id',
        'actor_id', 
        'reason'
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'recorded_at' => 'datetime'];
    }

    // Relationships
    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
