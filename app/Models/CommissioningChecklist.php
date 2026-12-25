<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $asset_id
 * @property string $item_name
 * @property bool $is_mandatory
 * @property bool $is_passed
 */
class CommissioningChecklist extends Model
{
    protected $fillable = ['asset_id', 'item_name', 'is_mandatory', 'is_passed', 'checked_by'];
}
