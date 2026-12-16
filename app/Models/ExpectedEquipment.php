<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpectedEquipment extends Model
{
    protected $table = 'expected_equipment';

    protected $fillable = [
        'asset_category_id',
        'name',
        'required_quantity',
        'notes',
    ];

    protected $casts = [
        'required_quantity' => 'integer',
    ];

    public function category()
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }
}