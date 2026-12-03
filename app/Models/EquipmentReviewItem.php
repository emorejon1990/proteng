<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EquipmentReviewItem extends Model
{
    protected $casts = [
        'installed_on' => 'date', 'findings' => 'array', 'replaced_at' => 'datetime',
        'removal_confirmed_at' => 'datetime', 'received_at' => 'datetime',
    ];
}
