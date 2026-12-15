<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Vendor extends Model
{
    protected $fillable = ['name', 'contact', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function serviceLogs()
    {
        return $this->hasMany(VendorServiceLog::class)->orderByDesc('called_at')->orderByDesc('id');
    }
}
