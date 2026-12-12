<?php

namespace App\Modules\Admin\Models;

use Illuminate\Database\Eloquent\Model;

class ZonePrice extends Model
{
    protected $fillable = [
        'pickup_zone',
        'delivery_zone',
        'price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
    ];
}
