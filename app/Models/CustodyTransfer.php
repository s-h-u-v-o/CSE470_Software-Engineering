<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustodyTransfer extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'asset_id',
        'from_user_id',
        'to_user_id',
        'created_by',
        'status',
        'notes',
        'sender_confirmed_at',
        'receiver_confirmed_at',
        'completed_at',
    ];

    protected $casts = [
        'sender_confirmed_at' => 'datetime',
        'receiver_confirmed_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function initiator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }
}