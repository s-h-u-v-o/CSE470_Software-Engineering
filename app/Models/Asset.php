<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 */
class Asset extends Model
{
    protected $fillable = ['asset_category_id', 'name', 'serial_number', 'lifecycle_state', 'custodian_id'];

    public function category()
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }
    public function statusEvents()
    {
        return $this->hasMany(StatusEvent::class);
    }
    public function commissioningChecklists()
    {
        return $this->hasMany(CommissioningChecklist::class);
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function holds()
    {
        return $this->hasMany(AssetHold::class);
    }
    
    public function receiving()
    {
        return $this->hasOne(Receiving::class);
    }

    public function warrantyTerms()
    {
        return $this->hasMany(WarrantyTerm::class);
    }

    public function calibrationRecords()
    {
        return $this->hasMany(CalibrationRecord::class);
    }

    public function correctiveActions()
    {
        return $this->hasMany(CorrectiveAction::class);
    }

    public function custodian()
    {
        return $this->belongsTo(User::class, 'custodian_id');
    }
}