<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OperatorAuthorization extends Model
{
    protected $fillable = [
        'user_id',
        'asset_category_id',
        'valid_from',
        'valid_to',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'datetime',
            'valid_to' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // ADD THIS RELATIONSHIP
    public function assetCategory()
    {
        return $this->belongsTo(AssetCategory::class);
    }
}
